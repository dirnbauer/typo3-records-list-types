<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Tests\Functional\Controller;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Backend\Clipboard\Clipboard;
use TYPO3\CMS\Backend\Context\PageContext;
use TYPO3\CMS\Backend\Context\PageContextFactory;
use TYPO3\CMS\Backend\Domain\Model\Language\PageLanguageInformation;
use TYPO3\CMS\Backend\Module\ModuleData;
use TYPO3\CMS\Backend\Module\ModuleInterface;
use TYPO3\CMS\Backend\Module\ModuleProvider;
use TYPO3\CMS\Backend\RecordList\DatabaseRecordList;
use TYPO3\CMS\Backend\Routing\Router;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\NormalizedParams;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Http\Uri;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Site\Entity\NullSite;
use TYPO3\CMS\Core\Site\Entity\SiteInterface;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;
use TYPO3\CMS\Core\Type\Bitmask\Permission;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;
use Webconsulting\RecordsListTypes\Controller\RecordListController;
use Webconsulting\RecordsListTypes\RecordList\AlternativeDatabaseRecordList;
use Webconsulting\RecordsListTypes\Service\RecordGridDataProvider;
use Webconsulting\RecordsListTypes\Service\RecordTranslationGroupingService;
use Webconsulting\RecordsListTypes\Service\RecordViewEnrichmentContext;
use Webconsulting\RecordsListTypes\Service\RecordViewEnrichmentService;

#[CoversClass(RecordListController::class)]
#[CoversClass(RecordViewEnrichmentService::class)]
final class RecordListControllerTest extends FunctionalTestCase
{
    protected array $testExtensionsToLoad = [
        'webconsulting/records-list-types',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/Pages.csv');
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/BackendUsers.csv');
        $this->setUpBackendUser(1);
        $GLOBALS['LANG'] = $this->get(LanguageServiceFactory::class)->createFromUserPreferences($GLOBALS['BE_USER']);
    }

    #[Test]
    public function rendersAllViewsWithStateAwareLabelsUnescapedSelectionAttrsClipboardAndTsConfigActions(): void
    {
        $pool = $this->get(ConnectionPool::class);
        $pool->getConnectionForTable('tt_content')->insert('tt_content', [
            'pid' => 1, 'header' => 'Rendered example record', 'CType' => 'text', 'bodytext' => 'Example body', 'hidden' => 1,
        ]);

        // 1. Every view renders the record cleanly; alternative views emit unescaped selection attributes.
        foreach (['list', 'grid', 'compact', 'teaser'] as $mode) {
            $response = $this->get(RecordListController::class)->mainAction($this->createBackendRequest(1, $mode));
            self::assertSame(200, $response->getStatusCode(), $mode);
            $html = (string)$response->getBody();
            self::assertStringContainsString('Rendered example record', $html, $mode);

            if ($mode !== 'list') {
                self::assertStringContainsString('data-multi-record-selection-identifier="t3-table-tt_content"', $html, $mode);
                self::assertStringContainsString('data-multi-record-selection-row-selection="true"', $html, $mode);
                self::assertStringContainsString('data-multi-record-selection-element="true"', $html, $mode);
                self::assertStringNotContainsString('data-multi-record-selection-row-selection=\"true\"', $html, $mode);
                self::assertStringNotContainsString('data-multi-record-selection-element=\"true\"', $html, $mode);
                self::assertStringNotContainsString('data-multi-record-selection-identifier=\"', $html, $mode);
            }
        }

        // 2. State-aware localized labels in Grid view.
        $gridHtml = (string)$this->get(RecordListController::class)->mainAction($this->createBackendRequest(1, 'grid'))->getBody();
        self::assertStringContainsString('title="Unhide record"', $gridHtml);
        self::assertStringContainsString('aria-label="Unhide record"', $gridHtml);
        self::assertStringNotContainsString('(currently hidden)', $gridHtml);
        self::assertStringContainsString('aria-pressed="true"', $gridHtml);
        self::assertStringContainsString('(reorderable list)', $gridHtml);
        self::assertStringContainsString('Drag and drop to reorder records', $gridHtml);
        self::assertStringNotContainsString('records_list_types.messages:', $gridHtml);

        // 3. Bulk clipboard actions follow normalized clipboard visibility.
        foreach ([true, false] as $clipboardShown) {
            $request = $this->createBackendRequest(1, 'grid');
            $moduleData = $request->getAttribute('moduleData');
            self::assertInstanceOf(ModuleData::class, $moduleData);
            $moduleData->set('clipBoard', $clipboardShown);
            $clipboard = GeneralUtility::makeInstance(Clipboard::class);
            $clipboard->initializeClipboard($request);
            $clipboard->setCmd(['setP' => 'tab_1']);
            $clipboard->endClipboard();

            $html = (string)$this->get(RecordListController::class)->mainAction($request)->getBody();
            self::assertSame($clipboardShown, str_contains($html, 'data-multi-record-selection-action="copyMarked"'));
        }

        // 4. Scalar Page TSconfig disables table header actions.
        $pool->getConnectionForTable('pages')->update('pages', [
            'TSconfig' => "mod.web_list.displayRecordDownload = 0\nmod.web_list.displayColumnSelector = 0",
        ], ['uid' => 1]);
        $this->get(CacheManager::class)->getCache('runtime')->flush();
        $noActionsHtml = (string)$this->get(RecordListController::class)->mainAction($this->createBackendRequest(1, 'grid'))->getBody();
        self::assertStringContainsString('Rendered example record', $noActionsHtml);
        self::assertStringNotContainsString('typo3-recordlist-record-download-button', $noActionsHtml);
        self::assertStringNotContainsString('typo3-backend-column-selector-button', $noActionsHtml);

        // 5. Preparing another AlternativeDatabaseRecordList does not mutate an existing instance.
        $first = GeneralUtility::makeInstance(AlternativeDatabaseRecordList::class);
        $first->setRequest($this->createBackendRequest(1, 'grid'));
        $first->start(1, 'pages', 0);
        $second = GeneralUtility::makeInstance(AlternativeDatabaseRecordList::class);
        $second->setRequest($this->createBackendRequest(1, 'grid'));
        $second->start(1, 'tt_content', 0);
        self::assertSame(['pages'], $first->getTablesToRender());
        self::assertSame(['tt_content'], $second->getTablesToRender());
    }

    #[Test]
    public function inaccessiblePagesTableVisibilityAndEditorTablePermissionsAreEnforced(): void
    {
        $method = new \ReflectionMethod(RecordListController::class, 'getSearchableTables');
        $controller = $this->createControllerForPage(1);

        // 1. Hidden/unknown tables are never searchable.
        $visibilityCases = [
            'unknown table' => [[], 'missing_table'],
            'hidden table' => [['hideTables' => 'tt_content'], 'tt_content'],
            'wildcard' => [['hideTables' => '*'], 'tt_content'],
            'table override' => [['table' => ['tt_content' => ['hideTable' => '1']]], 'tt_content'],
        ];
        foreach ($visibilityCases as $label => [$tsConfig, $table]) {
            $this->setControllerProperty($controller, 'modTSconfig', $tsConfig);
            self::assertSame(
                [],
                $method->invoke($controller, 1, $table, '', 0, new ServerRequest('https://example.test/typo3/')),
                $label,
            );
        }

        // 2. Editor table permissions gate explicitly requested tables.
        $this->setUpBackendUser(2);
        $this->setControllerProperty($controller, 'modTSconfig', []);
        foreach (['pages,tt_content' => ['tt_content'], 'pages' => []] as $allowedTables => $expected) {
            $GLOBALS['BE_USER']->groupData['tables_select'] = $allowedTables;
            self::assertSame(
                $expected,
                $method->invoke($controller, 1, 'tt_content', '', 0, new ServerRequest('https://example.test/typo3/')),
            );
        }

        // 3. Inaccessible page never renders records in any view mode.
        $this->get(ConnectionPool::class)->getConnectionForTable('tt_content')->insert('tt_content', [
            'pid' => 3, 'header' => 'Confidential record on inaccessible page', 'CType' => 'text',
        ]);
        $GLOBALS['BE_USER']->groupData['tables_select'] = 'pages,tt_content';
        foreach (['list', 'grid', 'compact', 'teaser'] as $mode) {
            $request = $this->createBackendRequest(3, $mode);
            $pageContext = $request->getAttribute('pageContext');
            self::assertInstanceOf(PageContext::class, $pageContext);
            self::assertFalse($pageContext->isAccessible());

            $response = $this->get(RecordListController::class)->mainAction($request);
            self::assertSame(200, $response->getStatusCode(), $mode);
            self::assertStringNotContainsString('Confidential record on inaccessible page', (string)$response->getBody(), $mode);
        }
    }

    #[Test]
    public function searchBoxAndEditReturnUrlsPreserveCustomViewState(): void
    {
        $controller = $this->createControllerForPage(1);
        $this->setControllerProperty($controller, 'table', 'tt_content');
        $this->setControllerProperty($controller, 'modTSconfig', []);

        $searchRequest = (new ServerRequest('https://example.test/typo3/module/records'))
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE)
            ->withQueryParams([
                'id' => 1,
                'displayMode' => 'grid',
                'recordFilters' => ['tt_content' => ['hidden' => '0']],
                'sort' => ['tt_content' => ['field' => 'header', 'direction' => 'desc']],
            ]);

        $html = $this->invokeRenderSearchBox($controller, $searchRequest, $this->get(DatabaseRecordList::class), 'hero', 1);
        $formAction = $this->extractFormAction($html);
        $params = $this->parseQueryParams($formAction);
        self::assertStringContainsString('/record', $formAction);
        self::assertSame('1', (string)($params['id'] ?? ''));
        self::assertSame('grid', $params['displayMode'] ?? null);
        self::assertSame('tt_content', $params['table'] ?? null);
        self::assertSame('0', $params['recordFilters']['tt_content']['hidden'] ?? null);
        self::assertSame('header', $params['sort']['tt_content']['field'] ?? null);
        self::assertSame('desc', $params['sort']['tt_content']['direction'] ?? null);
        self::assertStringContainsString('value="hero"', $html);

        $editRequest = (new ServerRequest('https://example.test/typo3/module/records'))
            ->withQueryParams([
                'id' => 1,
                'displayMode' => 'compact',
                'table' => 'tt_content',
                'recordFilters' => ['tt_content' => ['hidden' => '0']],
            ])
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE);

        $enrichmentService = $this->get(RecordViewEnrichmentService::class);
        self::assertInstanceOf(RecordViewEnrichmentService::class, $enrichmentService);
        $record = $enrichmentService->enrichRecordWithEditUrls(
            ['uid' => 42, 'tableName' => 'tt_content', 'rawRecord' => ['uid' => 42, 'pid' => 1]],
            new RecordViewEnrichmentContext($this->createPageContext(1), 'compact', $editRequest),
        );

        self::assertIsString($record['editUrl'] ?? null);
        self::assertIsString($record['contextualEditUrl'] ?? null);
        self::assertNotSame('', $record['editUrl']);
        self::assertNotSame('', $record['contextualEditUrl']);
        $editParams = $this->parseQueryParams($record['editUrl']);
        $returnParams = $this->parseQueryParams((string)($editParams['returnUrl'] ?? ''));
        self::assertSame('edit', $editParams['edit']['tt_content'][42] ?? null);
        self::assertSame('records', $editParams['module'] ?? null);
        self::assertSame('1', (string)($returnParams['id'] ?? ''));
        self::assertSame('compact', $returnParams['displayMode'] ?? null);
        self::assertSame('tt_content', $returnParams['table'] ?? null);
        self::assertSame('0', $returnParams['recordFilters']['tt_content']['hidden'] ?? null);
    }

    #[Test]
    public function orphanedLanguagesAreMarkedOnListedRecordsConnectedTranslationsAndPageTranslations(): void
    {
        $enrichmentService = $this->get(RecordViewEnrichmentService::class);
        self::assertInstanceOf(RecordViewEnrichmentService::class, $enrichmentService);

        // 1. Direct listed records on page 1 vs other pages.
        $basicContext = new RecordViewEnrichmentContext($this->createPageContext(1), 'grid', null, [5]);
        $directRecords = $enrichmentService->enrichRecordsWithLanguageInfo([
            ['uid' => 10, 'rawRecord' => ['uid' => 10, 'pid' => 1, 'sys_language_uid' => 5]],
            ['uid' => 11, 'rawRecord' => ['uid' => 11, 'pid' => 2, 'sys_language_uid' => 5]],
            ['uid' => 12, 'rawRecord' => ['uid' => 12, 'pid' => 1, 'sys_language_uid' => 0]],
        ], 'tt_content', $basicContext);
        self::assertSame('Unknown language [ID: 5]', $directRecords[0]['orphanedLanguageWarning'] ?? null);
        self::assertSame('Unknown language [ID: 5]', $directRecords[0]['languageTitle'] ?? null);
        self::assertSame('', $directRecords[1]['orphanedLanguageWarning'] ?? null);
        self::assertSame('', $directRecords[2]['orphanedLanguageWarning'] ?? null);

        // 2. Connected translations + page translations in orphaned languages.
        $connection = $this->get(ConnectionPool::class)->getConnectionForTable('tt_content');
        $connection->insert('tt_content', ['uid' => 500, 'pid' => 1, 'header' => 'Default Parent', 'CType' => 'text', 'sys_language_uid' => 0, 'l18n_parent' => 0]);
        $connection->insert('tt_content', ['uid' => 501, 'pid' => 1, 'header' => 'German Translation', 'CType' => 'text', 'sys_language_uid' => 1, 'l18n_parent' => 500]);
        $connection->insert('tt_content', ['uid' => 502, 'pid' => 1, 'header' => 'French Orphaned Translation', 'CType' => 'text', 'sys_language_uid' => 2, 'l18n_parent' => 500]);
        $connection->insert('tt_content', ['uid' => 503, 'pid' => 1, 'header' => 'Unconfigured Orphaned Translation', 'CType' => 'text', 'sys_language_uid' => 5, 'l18n_parent' => 500]);

        $german = new SiteLanguage(1, 'de_DE.UTF-8', new Uri('https://example.test/de/'), ['title' => 'German', 'flag' => 'flags-de']);
        $french = new SiteLanguage(2, 'fr_FR.UTF-8', new Uri('https://example.test/fr/'), ['title' => 'French', 'flag' => 'flags-fr']);
        $site = self::createStub(SiteInterface::class);
        $site->method('getAvailableLanguages')->willReturn([1 => $german, 2 => $french]);

        $pageContext = new PageContext(
            pageId: 1,
            pageRecord: ['uid' => 1, 'title' => 'Test Page'],
            site: $site,
            rootLine: [],
            pageTsConfig: [],
            selectedLanguageIds: [0, 1],
            languageInformation: new PageLanguageInformation(1, [], [], [], [], false, []),
            pagePermissions: new Permission(Permission::ALL),
        );

        $context = new RecordViewEnrichmentContext($pageContext, 'grid', null, [2, 5]);
        $grouped = $this->get(RecordTranslationGroupingService::class)->groupTranslationsOnRecords([
            ['uid' => 500, 'pid' => 1, 'tableName' => 'tt_content', 'rawRecord' => ['uid' => 500, 'pid' => 1, 'sys_language_uid' => 0, 'l18n_parent' => 0]],
        ], 'tt_content', 1, $this->get(RecordGridDataProvider::class), $context);

        self::assertCount(1, $grouped);
        $translations = $grouped[0]['translations'] ?? [];
        self::assertIsArray($translations);
        self::assertSame([1, 2, 5], array_column($translations, 'languageId'));
        self::assertSame('', $translations[0]['orphanedLanguageWarning'] ?? null);
        self::assertSame('German', $translations[0]['languageTitle'] ?? null);
        self::assertNotSame('', $translations[1]['orphanedLanguageWarning'] ?? null);
        self::assertSame('French', $translations[1]['languageTitle'] ?? null);
        self::assertSame('flags-fr', $translations[1]['languageFlagIdentifier'] ?? null);
        self::assertSame('Unknown language [ID: 5]', $translations[2]['orphanedLanguageWarning'] ?? null);
        self::assertSame('Unknown language [ID: 5]', $translations[2]['languageTitle'] ?? null);
        self::assertSame('', $translations[2]['languageFlagIdentifier'] ?? null);

        $pageTranslationRow = [['uid' => 70, 'rawRecord' => ['uid' => 70, 'pid' => 0, 'l10n_parent' => 1, 'sys_language_uid' => 5]]];
        $markedPageTrans = $enrichmentService->enrichRecordsWithLanguageInfo(
            $pageTranslationRow,
            'pages',
            new RecordViewEnrichmentContext($pageContext, 'grid', null, [5], true),
        );
        self::assertSame('Unknown language [ID: 5]', $markedPageTrans[0]['orphanedLanguageWarning'] ?? null);
        self::assertSame('', $enrichmentService->enrichRecordsWithLanguageInfo($pageTranslationRow, 'pages', $context)[0]['orphanedLanguageWarning'] ?? null);

        $this->get(ConnectionPool::class)->getConnectionForTable('pages')->insert('pages', [
            'uid' => 70, 'pid' => 0, 'l10n_parent' => 1, 'sys_language_uid' => 5, 'title' => 'Orphaned Page Translation', 'doktype' => 1,
        ]);
        $controller = $this->get(RecordListController::class);
        $this->setControllerProperty($controller, 'pageContext', $pageContext);
        $this->setControllerProperty($controller, 'orphanedLanguageIds', [5]);
        $fetchedPageTranslations = (new \ReflectionMethod(RecordListController::class, 'fetchPageTranslationRecords'))->invoke($controller, 1);
        self::assertIsArray($fetchedPageTranslations);
        self::assertContains(70, array_column($fetchedPageTranslations, 'uid'));
    }

    private function createBackendRequest(int $pageId, string $mode): ServerRequestInterface
    {
        $module = $this->get(ModuleProvider::class)->getModule('records');
        self::assertInstanceOf(ModuleInterface::class, $module);
        $route = $this->get(Router::class)->getRoute('records');
        self::assertNotNull($route);
        $route->setOption('_identifier', 'records');
        $request = (new ServerRequest('https://example.test/typo3/module/content/records', 'GET', serverParams: [
            'HTTP_HOST' => 'example.test', 'SCRIPT_NAME' => '/index.php',
            'SCRIPT_FILENAME' => $this->instancePath . '/public/index.php', 'HTTPS' => 'on',
        ]))
            ->withQueryParams(['id' => $pageId, 'table' => 'tt_content', 'displayMode' => $mode])
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE)
            ->withAttribute('site', new NullSite())
            ->withAttribute('module', $module)
            ->withAttribute('moduleData', ModuleData::createFromModule($module, []))
            ->withAttribute('route', $route);
        $request = $request->withAttribute('normalizedParams', NormalizedParams::createFromRequest($request));
        $request = $request->withAttribute('pageContext', $this->get(PageContextFactory::class)->createFromRequest($request, $pageId, $GLOBALS['BE_USER']));
        $GLOBALS['TYPO3_REQUEST'] = $request;
        return $request;
    }

    private function createControllerForPage(int $pageId): RecordListController
    {
        $controller = $this->get(RecordListController::class);
        self::assertInstanceOf(RecordListController::class, $controller);
        $this->setControllerProperty($controller, 'pageContext', $this->createPageContext($pageId));

        return $controller;
    }

    private function createPageContext(int $pageId): PageContext
    {
        $site = self::createStub(SiteInterface::class);
        $site->method('getAvailableLanguages')->willReturn([]);

        return new PageContext(
            pageId: $pageId,
            pageRecord: ['uid' => $pageId, 'title' => 'Test Page'],
            site: $site,
            rootLine: [],
            pageTsConfig: [],
            selectedLanguageIds: [0],
            languageInformation: new PageLanguageInformation($pageId, [], [], [], [], false, []),
            pagePermissions: new Permission(Permission::ALL),
        );
    }

    private function invokeRenderSearchBox(
        RecordListController $controller,
        ServerRequestInterface $request,
        DatabaseRecordList $dbList,
        string $searchWord,
        int $searchLevels,
    ): string {
        $result = (new \ReflectionMethod(RecordListController::class, 'renderSearchBox'))
            ->invoke($controller, $request, $dbList, $searchWord, $searchLevels);
        self::assertIsString($result);

        return $result;
    }

    private function setControllerProperty(RecordListController $controller, string $propertyName, mixed $value): void
    {
        $reflectionClass = new \ReflectionClass($controller);
        while (!$reflectionClass->hasProperty($propertyName) && ($parent = $reflectionClass->getParentClass()) !== false) {
            $reflectionClass = $parent;
        }
        $reflectionClass->getProperty($propertyName)->setValue($controller, $value);
    }

    private function extractFormAction(string $html): string
    {
        preg_match('/<form[^>]+action="([^"]+)"/', $html, $matches);
        self::assertNotSame([], $matches, 'Search box form action was not rendered.');

        return html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5);
    }

    /**
     * @return array<string, mixed>
     */
    private function parseQueryParams(string $url): array
    {
        $query = parse_url($url, PHP_URL_QUERY);
        self::assertIsString($query, 'URL does not contain a query string: ' . $url);
        parse_str($query, $parsed);
        $params = [];
        foreach ($parsed as $key => $value) {
            $params[(string)$key] = $value;
        }

        return $params;
    }
}
