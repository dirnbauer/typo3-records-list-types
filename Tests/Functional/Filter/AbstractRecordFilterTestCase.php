<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Tests\Functional\Filter;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Psr\Http\Message\ServerRequestInterface;
use Symfony\Component\Routing\Route as SymfonyRoute;
use TYPO3\CMS\Backend\Context\PageContextFactory;
use TYPO3\CMS\Backend\Module\ModuleData;
use TYPO3\CMS\Backend\Module\ModuleInterface;
use TYPO3\CMS\Backend\Module\ModuleProvider;
use TYPO3\CMS\Backend\Routing\Route;
use TYPO3\CMS\Backend\Routing\Router;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Configuration\SiteWriter;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\WorkspaceAspect;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Exception\SiteNotFoundException;
use TYPO3\CMS\Core\Http\NormalizedParams;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Site\Entity\NullSite;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;
use Webconsulting\RecordsListTypes\Controller\RecordListController;

/**
 * Shared set-up for the record filter tests.
 *
 * Every test renders the Records module through the XCLASSed controller with a
 * request that looks like the one the backend middleware stack would hand over,
 * and then reads the listed records back from the HTML. Workspace versions are
 * created through DataHandler inside a real workspace, never by hand.
 */
abstract class AbstractRecordFilterTestCase extends FunctionalTestCase
{
    protected const int ADMIN = 1;
    protected const int EDITOR = 2;

    protected const int LIVE = 0;
    protected const int WORKSPACE = 1;
    protected const int OTHER_WORKSPACE = 2;

    protected const int ROOT_PAGE = 1;
    protected const int STORAGE = 10;
    protected const int SUB_STORAGE = 11;
    protected const int RESTRICTED_STORAGE = 12;
    protected const int SECOND_STORAGE = 13;

    protected const int GERMAN = 1;

    protected const string ITEM_TABLE = 'tx_testfilterfixture_item';
    protected const string PLAIN_TABLE = 'tx_testfilterfixture_plain';

    protected array $coreExtensionsToLoad = ['workspaces'];

    protected array $testExtensionsToLoad = [
        'webconsulting/records-list-types',
        __DIR__ . '/Fixtures/Extensions/test_filter_fixture',
    ];

    /**
     * Records created through add(): table => label => uid.
     *
     * @var array<string, array<string, int>>
     */
    private array $registry = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->registry = [];
        $this->importCSVDataSet(__DIR__ . '/Fixtures/Base.csv');
        $this->writeSiteConfiguration();
        $this->logIn(self::ADMIN);
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['TYPO3_REQUEST']);
        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // Backend user and workspace
    // ------------------------------------------------------------------

    protected function logIn(int $userUid): BackendUserAuthentication
    {
        $backendUser = $this->setUpBackendUser($userUid);
        $GLOBALS['LANG'] = $this->get(LanguageServiceFactory::class)->createFromUserPreferences($backendUser);
        $this->switchWorkspace(self::LIVE);

        return $backendUser;
    }

    protected function backendUser(): BackendUserAuthentication
    {
        $backendUser = $GLOBALS['BE_USER'] ?? null;
        self::assertInstanceOf(BackendUserAuthentication::class, $backendUser);

        return $backendUser;
    }

    /**
     * Mirrors what the backend middleware does for a request: the user object
     * and the context aspect always carry the same workspace id.
     */
    protected function switchWorkspace(int $workspaceId): void
    {
        self::assertTrue(
            $this->backendUser()->setTemporaryWorkspace($workspaceId),
            'The backend user has no access to workspace ' . $workspaceId,
        );
        $this->get(Context::class)->setAspect('workspace', new WorkspaceAspect($workspaceId));
        $this->get(CacheManager::class)->getCache('runtime')->flush();
    }

    // ------------------------------------------------------------------
    // Data
    // ------------------------------------------------------------------

    /**
     * Creates a record in the current workspace and remembers it under a
     * label, so assertions can talk about "the hidden one" instead of uid 7.
     *
     * @param array<string, mixed> $fields
     */
    protected function add(string $table, string $label, array $fields, int $pageId = self::STORAGE): int
    {
        self::assertArrayNotHasKey($label, $this->registry[$table] ?? [], 'Duplicate fixture label ' . $label);
        $uid = $this->createRecord($table, $pageId, $fields);
        $this->registry[$table][$label] = $uid;

        return $uid;
    }

    protected function uid(string $table, string $label): int
    {
        $uid = $this->registry[$table][$label] ?? null;
        self::assertIsInt($uid, 'Unknown fixture label ' . $label . ' for ' . $table);

        return $uid;
    }

    /**
     * Labels of the records a rendered list shows for a table, sorted. A
     * workspace row that is listed under its version uid (a moved record)
     * is reported under the label of its live record.
     *
     * @return list<string>
     */
    protected function listed(RenderedRecordList $list, string $table): array
    {
        $labelsByUid = array_flip($this->registry[$table] ?? []);
        $labels = [];
        foreach ($list->uids($table) as $uid) {
            $labels[] = $labelsByUid[$uid] ?? $labelsByUid[$this->liveUid($table, $uid)] ?? 'uid:' . $uid;
        }
        sort($labels);

        return $labels;
    }

    /**
     * @param list<string> $expectedLabels
     */
    protected function assertListed(array $expectedLabels, RenderedRecordList $list, string $table, string $message = ''): void
    {
        sort($expectedLabels);
        self::assertSame($expectedLabels, $this->listed($list, $table), $message);
    }

    /**
     * Asserts the listed records and that the heading count agrees with them.
     *
     * @param list<string> $expectedLabels
     */
    protected function assertListedAndCounted(array $expectedLabels, RenderedRecordList $list, string $table, string $message = ''): void
    {
        $this->assertListed($expectedLabels, $list, $table, $message);
        if ($expectedLabels === [] && !$list->hasTable($table)) {
            // The classic List View renders no table section at all when nothing is listed.
            return;
        }
        self::assertSame(
            count($expectedLabels),
            $list->headingCount($table),
            trim($message . ' The heading count must agree with the listed records.'),
        );
    }

    private function liveUid(string $table, int $uid): int
    {
        $row = $this->rawRows($table, 'uid = ' . $uid)[0] ?? [];
        $liveUid = $row['t3ver_oid'] ?? 0;

        return is_numeric($liveUid) && (int)$liveUid > 0 ? (int)$liveUid : $uid;
    }

    /**
     * Request parameters of a single-table list with the filter panel open.
     *
     * @param array<string, mixed> $filterValues Values keyed by filter id.
     * @param array<string, mixed> $additional
     * @return array<string, mixed>
     */
    protected static function listQuery(string $table, string $viewMode, array $filterValues = [], array $additional = []): array
    {
        $query = ['table' => $table, 'displayMode' => $viewMode, 'filters' => '1'];
        if ($filterValues !== []) {
            $query['recordFilters'] = [$table => $filterValues];
        }

        return array_replace($query, $additional);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function viewModes(): iterable
    {
        foreach (['list', 'grid', 'compact', 'teaser'] as $viewMode) {
            yield $viewMode => [$viewMode];
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function alternativeViewModes(): iterable
    {
        foreach (['grid', 'compact', 'teaser'] as $viewMode) {
            yield $viewMode => [$viewMode];
        }
    }

    /**
     * Creates a record through DataHandler in the current workspace.
     *
     * @param array<string, mixed> $fields
     */
    protected function createRecord(string $table, int $pageId, array $fields): int
    {
        $placeholder = 'NEW' . bin2hex(random_bytes(6));
        $dataHandler = $this->runDataHandler([$table => [$placeholder => ['pid' => $pageId] + $fields]], []);
        $uid = $dataHandler->substNEWwithIDs[$placeholder] ?? null;
        self::assertIsInt($uid, 'DataHandler did not create the ' . $table . ' record.');

        return $uid;
    }

    /**
     * Changes a record through DataHandler in the current workspace. Inside a
     * workspace this creates (or updates) the workspace version.
     *
     * @param array<string, mixed> $fields
     */
    protected function modifyRecord(string $table, int $uid, array $fields): void
    {
        $this->runDataHandler([$table => [$uid => $fields]], []);
    }

    protected function deleteRecord(string $table, int $uid): void
    {
        $this->runDataHandler([], [$table => [$uid => ['delete' => 1]]]);
    }

    /**
     * @param int $target Page uid, or the negative uid of the record to move after.
     */
    protected function moveRecord(string $table, int $uid, int $target): void
    {
        $this->runDataHandler([], [$table => [$uid => ['move' => $target]]]);
    }

    protected function localizeRecord(string $table, int $uid, int $languageId): int
    {
        $dataHandler = $this->runDataHandler([], [$table => [$uid => ['localize' => $languageId]]]);
        $translationUid = $dataHandler->copyMappingArray_merged[$table][$uid] ?? null;
        self::assertIsInt($translationUid, 'DataHandler did not localize ' . $table . ':' . $uid);

        return $translationUid;
    }

    /**
     * @param array<string, array<int|string, array<string, mixed>>> $dataMap
     * @param array<string, array<int|string, array<string, mixed>>> $commandMap
     */
    protected function runDataHandler(array $dataMap, array $commandMap): DataHandler
    {
        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start($dataMap, $commandMap);
        $dataHandler->process_datamap();
        $dataHandler->process_cmdmap();
        self::assertSame([], $dataHandler->errorLog, 'DataHandler reported errors.');
        $this->get(CacheManager::class)->getCache('runtime')->flush();

        return $dataHandler;
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function rawRows(string $table, string $where = '1=1'): array
    {
        $queryBuilder = $this->get(ConnectionPool::class)->getQueryBuilderForTable($table);
        $queryBuilder->getRestrictions()->removeAll();
        $rows = $queryBuilder->select('*')->from($table)->where($where)->executeQuery()->fetchAllAssociative();

        return array_values($rows);
    }

    /**
     * Values of one column for all non-deleted live and workspace rows of a
     * table, used to prove that a fixture is stored the way a test assumes.
     *
     * @return list<mixed>
     */
    protected function storedValues(string $table, string $field, ?string $orderBy = null): array
    {
        $queryBuilder = $this->get(ConnectionPool::class)->getQueryBuilderForTable($table);
        $queryBuilder->getRestrictions()->removeAll();
        $values = $queryBuilder
            ->select($field)
            ->from($table)
            ->where($queryBuilder->expr()->eq('deleted', 0))
            ->orderBy($orderBy ?? $field)
            ->executeQuery()
            ->fetchFirstColumn();

        return array_values($values);
    }

    /**
     * Short name of the database platform the suite runs on, e.g. "SQLite".
     */
    protected function databasePlatformName(): string
    {
        $platform = $this->connection('pages')->getDatabasePlatform();

        return match (true) {
            $platform instanceof SQLitePlatform => 'SQLite',
            $platform instanceof MariaDBPlatform => 'MariaDB',
            $platform instanceof AbstractMySQLPlatform => 'MySQL',
            $platform instanceof PostgreSQLPlatform => 'PostgreSQL',
            default => $platform::class,
        };
    }

    protected function connection(string $table): Connection
    {
        return $this->get(ConnectionPool::class)->getConnectionForTable($table);
    }

    protected function setPageTsConfig(int $pageId, string $tsConfig): void
    {
        $this->connection('pages')->update('pages', ['TSconfig' => $tsConfig], ['uid' => $pageId]);
        $this->get(CacheManager::class)->getCache('runtime')->flush();
    }

    // ------------------------------------------------------------------
    // Requests and rendering
    // ------------------------------------------------------------------

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed>|null $body
     */
    protected function createListRequest(int $pageId, array $query = [], ?array $body = null): ServerRequestInterface
    {
        $module = $this->get(ModuleProvider::class)->getModule('records');
        self::assertInstanceOf(ModuleInterface::class, $module);
        $symfonyRoute = $this->get(Router::class)->getRoute('records');
        self::assertInstanceOf(SymfonyRoute::class, $symfonyRoute);
        // Same conversion as Router::matchResult() applies to the matched route.
        $route = Route::fromSymfonyRoute($symfonyRoute, 'records');

        try {
            $site = $this->get(SiteFinder::class)->getSiteByPageId($pageId === 0 ? self::ROOT_PAGE : $pageId);
        } catch (SiteNotFoundException) {
            $site = new NullSite();
        }

        $backendUser = $this->backendUser();
        $storedModuleData = $backendUser->getModuleData('records');
        $request = (new ServerRequest(
            'https://example.test/typo3/module/content/records',
            $body === null ? 'GET' : 'POST',
            serverParams: [
                'HTTP_HOST' => 'example.test',
                'SCRIPT_NAME' => '/index.php',
                'SCRIPT_FILENAME' => $this->instancePath . '/public/index.php',
                'HTTPS' => 'on',
            ],
        ))
            ->withQueryParams(['id' => $pageId] + $query)
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE)
            ->withAttribute('site', $site)
            ->withAttribute('module', $module)
            ->withAttribute('moduleData', ModuleData::createFromModule($module, is_array($storedModuleData) ? $storedModuleData : []))
            ->withAttribute('route', $route);
        if ($body !== null) {
            $request = $request->withParsedBody($body);
        }
        $request = $request->withAttribute('normalizedParams', NormalizedParams::createFromRequest($request));
        $request = $request->withAttribute(
            'pageContext',
            $this->get(PageContextFactory::class)->createFromRequest($request, $pageId, $backendUser),
        );
        $GLOBALS['TYPO3_REQUEST'] = $request;

        return $request;
    }

    /**
     * Renders the Records module exactly once for the given request data.
     *
     * @param array<string, mixed> $query
     * @param array<string, mixed>|null $body
     */
    protected function renderList(int $pageId, array $query = [], ?array $body = null): RenderedRecordList
    {
        $controller = $this->get(RecordListController::class);
        self::assertInstanceOf(RecordListController::class, $controller);
        $response = $controller->mainAction($this->createListRequest($pageId, $query, $body));
        self::assertSame(200, $response->getStatusCode());

        return new RenderedRecordList((string)$response->getBody());
    }

    private function writeSiteConfiguration(): void
    {
        $this->get(SiteWriter::class)->write('filter-test', [
            'rootPageId' => self::ROOT_PAGE,
            'base' => 'https://example.test/',
            'languages' => [
                [
                    'title' => 'English',
                    'enabled' => true,
                    'languageId' => 0,
                    'base' => '/',
                    'locale' => 'en_US.UTF-8',
                    'navigationTitle' => 'English',
                    'flag' => 'us',
                ],
                [
                    'title' => 'German',
                    'enabled' => true,
                    'languageId' => self::GERMAN,
                    'base' => '/de/',
                    'locale' => 'de_DE.UTF-8',
                    'navigationTitle' => 'Deutsch',
                    'flag' => 'de',
                ],
            ],
            'errorHandling' => [],
            'routes' => [],
        ]);
    }
}
