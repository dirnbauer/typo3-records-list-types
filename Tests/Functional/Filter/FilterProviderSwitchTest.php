<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Tests\Functional\Filter;

use GeorgRinger\RecordlistFilter\EventListener\ApplyFilter;
use GeorgRinger\RecordlistFilter\EventListener\RenderFilter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Symfony\Component\Routing\Route as SymfonyRoute;
use TYPO3\CMS\Backend\Controller\Event\RenderAdditionalContentToRecordListEvent;
use TYPO3\CMS\Backend\Module\ModuleInterface;
use TYPO3\CMS\Backend\Module\ModuleProvider;
use TYPO3\CMS\Backend\RecordList\DatabaseRecordList;
use TYPO3\CMS\Backend\Routing\Route;
use TYPO3\CMS\Backend\Routing\Router;
use TYPO3\CMS\Backend\View\Event\ModifyDatabaseQueryForRecordListingEvent;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\EventDispatcher\ListenerProvider;
use TYPO3\CMS\Core\Http\MiddlewareStackResolver;
use TYPO3\CMS\Core\Http\Response;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use Webconsulting\RecordsListTypes\Integration\RecordlistFilter\RecordlistFilterApplyGate;
use Webconsulting\RecordsListTypes\Integration\RecordlistFilter\RecordlistFilterEditorAttributesListener;
use Webconsulting\RecordsListTypes\Integration\RecordlistFilter\RecordlistFilterNoticeRenderer;
use Webconsulting\RecordsListTypes\Integration\RecordlistFilter\RecordlistFilterRenderGate;
use Webconsulting\RecordsListTypes\Integration\RecordlistFilter\RecordlistFilterRouteGuardMiddleware;
use Webconsulting\RecordsListTypes\Service\PageAccessResolver;
use Webconsulting\RecordsListTypes\Service\RecordFilterProviderResolver;

/**
 * End-to-end verification of the filter provider switch and the integration
 * with georgringer/recordlist-filter.
 */
#[CoversClass(PageAccessResolver::class)]
#[CoversClass(RecordFilterProviderResolver::class)]
#[CoversClass(RecordlistFilterApplyGate::class)]
#[CoversClass(RecordlistFilterRenderGate::class)]
#[CoversClass(RecordlistFilterNoticeRenderer::class)]
#[CoversClass(RecordlistFilterEditorAttributesListener::class)]
#[CoversClass(RecordlistFilterRouteGuardMiddleware::class)]
final class FilterProviderSwitchTest extends AbstractRecordFilterTestCase
{
    protected array $testExtensionsToLoad = [
        'georgringer/recordlist-filter',
        'webconsulting/records-list-types',
        __DIR__ . '/Fixtures/Extensions/test_filter_fixture',
    ];

    #[Test]
    public function listenerIdentifiersResolveToTheProviderGates(): void
    {
        $definitions = $this->get(ListenerProvider::class)->getAllListenerDefinitions();

        self::assertSame(
            RecordlistFilterApplyGate::class,
            $definitions[ModifyDatabaseQueryForRecordListingEvent::class]['recordlist-filter/apply']['service'] ?? null,
        );
        self::assertSame(
            RecordlistFilterRenderGate::class,
            $definitions[RenderAdditionalContentToRecordListEvent::class]['recordlist-filter/render']['service'] ?? null,
        );
        self::assertInstanceOf(ApplyFilter::class, $this->get(ApplyFilter::class));
        self::assertInstanceOf(RenderFilter::class, $this->get(RenderFilter::class));
    }

    #[Test]
    public function nativeProviderUsesOnlyNativeFiltersAndSuppressesRecordlistFilter(): void
    {
        $this->add('tt_content', 'alpha', ['header' => 'Alpha story']);
        $this->add('tt_content', 'beta', ['header' => 'Beta story']);
        $this->saveExternalFilter('tt_content', 'header', 'contains', 'Beta', overview: true);

        $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', 'list', ['title' => 'Alpha']));

        $this->assertListedAndCounted(['alpha'], $list, 'tt_content');
        self::assertTrue($list->hasFilterPanel());
        self::assertSame(0, $list->count('recordlist-filter-editor'));
        self::assertSame(0, $list->count('recordlist-filter-triggers'));
    }

    #[Test]
    #[DataProvider('viewModes')]
    public function recordlistFilterProviderFiltersAcrossAllViewsAndDisablesNativeFilters(string $viewMode): void
    {
        $this->setPageTsConfig(self::STORAGE, 'mod.web_list.filters.provider = recordlist_filter');
        $this->add('tt_content', 'alpha', ['header' => 'Alpha story']);
        $this->add('tt_content', 'beta', ['header' => 'Beta story']);
        $this->saveExternalFilter('tt_content', 'header', 'contains', 'Beta');

        // Pass native request parameters alongside; they must be ignored.
        $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['title' => 'Alpha']));

        $this->assertListedAndCounted(['beta'], $list, 'tt_content');
        self::assertFalse($list->hasFilterPanel(), 'Native filter panel must be off.');
        self::assertStringNotContainsString('Show filters', $list->html, 'Native "Show filters" menu entry must be off.');
        self::assertSame(1, $list->count('recordlist-filter-editor'));
    }

    #[Test]
    public function enabledZeroTurnsBothFilterProvidersOff(): void
    {
        $this->setPageTsConfig(
            self::STORAGE,
            "mod.web_list.filters.enabled = 0\nmod.web_list.filters.provider = recordlist_filter",
        );
        $this->add('tt_content', 'alpha', ['header' => 'Alpha story']);
        $this->add('tt_content', 'beta', ['header' => 'Beta story']);
        $this->saveExternalFilter('tt_content', 'header', 'contains', 'Beta', overview: true);

        $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', 'grid', ['title' => 'Alpha']));

        $this->assertListedAndCounted(['alpha', 'beta'], $list, 'tt_content');
        self::assertFalse($list->hasFilterPanel());
        self::assertSame(0, $list->count('recordlist-filter-editor'));
    }

    #[Test]
    public function autoProviderSelectsRecordlistFilterWhenLoaded(): void
    {
        $this->setPageTsConfig(self::STORAGE, 'mod.web_list.filters.provider = auto');
        $this->add('tt_content', 'alpha', ['header' => 'Alpha story']);
        $this->add('tt_content', 'beta', ['header' => 'Beta story']);
        $this->saveExternalFilter('tt_content', 'header', 'contains', 'Beta');

        $list = $this->renderList(self::STORAGE, ['table' => 'tt_content', 'displayMode' => 'grid']);

        $this->assertListedAndCounted(['beta'], $list, 'tt_content');
        self::assertFalse($list->hasFilterPanel());
        self::assertSame(1, $list->count('recordlist-filter-editor'));
    }

    #[Test]
    public function userTsConfigOverridesPageTsConfigProvider(): void
    {
        $this->setPageTsConfig(self::STORAGE, 'mod.web_list.filters.provider = native');
        $this->setUserTsConfig(self::EDITOR, 'page.mod.web_list.filters.provider = recordlist_filter');
        $this->add('tt_content', 'alpha', ['header' => 'Alpha story']);
        $this->add('tt_content', 'beta', ['header' => 'Beta story']);

        $this->logIn(self::EDITOR);
        $this->saveExternalFilter('tt_content', 'header', 'contains', 'Beta');

        $list = $this->renderList(self::STORAGE, ['table' => 'tt_content', 'displayMode' => 'compact']);

        $this->assertListedAndCounted(['beta'], $list, 'tt_content');
        self::assertSame(1, $list->count('recordlist-filter-editor'));
        self::assertFalse($list->hasFilterPanel());
    }

    #[Test]
    public function allTablesAlternativeViewShowsNoticeWithLinksForMatchingAndZeroMatchTablesOnly(): void
    {
        $this->setPageTsConfig(self::STORAGE, 'mod.web_list.filters.provider = recordlist_filter');
        $this->add('tt_content', 'alpha', ['header' => 'Alpha story']);
        $this->add(self::ITEM_TABLE, 'item', ['title' => 'Matching item']);
        // fe_groups is not in EDITOR's tables_select in Base.csv; create a record as admin.
        $this->add('fe_groups', 'group', ['title' => 'Restricted group']);

        $this->logIn(self::EDITOR);
        // Saved overview filter on tt_content that matches NOTHING (so tt_content is dropped from the overview).
        $this->saveExternalFilter('tt_content', 'header', 'contains', 'no-such-match', overview: true);
        // Saved overview filter on ITEM_TABLE that DOES match a record.
        $this->saveExternalFilter(self::ITEM_TABLE, 'title', 'contains', 'Matching', overview: true);
        // Saved overview filter on fe_users, which has NO records on STORAGE.
        $this->saveExternalFilter('fe_users', 'username', 'contains', 'alice', overview: true);
        // Saved overview filter on fe_groups, which has a record on STORAGE but EDITOR may not read.
        $this->saveExternalFilter('fe_groups', 'title', 'contains', 'Restricted', overview: true);

        $list = $this->renderList(self::STORAGE, ['displayMode' => 'grid']);

        self::assertSame(0, $list->count('recordlist-filter-triggers'), 'Core-markup triggers must not be rendered in alternative all-tables views.');
        self::assertSame(0, $list->count('recordlist-filter-editor'));
        self::assertFalse($list->hasTable('tt_content'), 'Zero-match filter drops the table from the all-tables list.');
        $this->assertListed(['item'], $list, self::ITEM_TABLE);

        $noticeText = $list->text('[data-records-list-types-notice="saved-filters"]');
        self::assertNotNull($noticeText);
        self::assertStringContainsString('saved filter', $noticeText);

        $linkedTables = $list->attributeValues('[data-records-list-types-notice="saved-filters"] a[data-records-list-types-saved-filter-table]', 'data-records-list-types-saved-filter-table');
        self::assertSame(['tt_content', self::ITEM_TABLE], $linkedTables);

        $links = $list->hrefs('[data-records-list-types-notice="saved-filters"] a[data-records-list-types-saved-filter-table="tt_content"]');
        self::assertCount(1, $links);
        $query = RenderedRecordList::queryOf($links[0]);
        self::assertSame((string)self::STORAGE, (string)($query['id'] ?? ''));
        self::assertSame('tt_content', $query['table'] ?? null);
        self::assertSame('grid', $query['displayMode'] ?? null);

        // In classic List view all-tables mode, recordlist_filter renders its own triggers instead of our notice.
        $classicList = $this->renderList(self::STORAGE, ['displayMode' => 'list']);
        self::assertSame(1, $classicList->count('recordlist-filter-triggers'));
        self::assertNull($classicList->text('[data-records-list-types-notice="saved-filters"]'));
    }

    #[Test]
    public function overviewSavedFilterNoticeDoesNotRevealUnreadableChildPagesOrHiddenTables(): void
    {
        $this->setPageTsConfig(
            self::SECOND_STORAGE,
            "mod.web_list.filters.provider = recordlist_filter\nmod.web_list.hideTables = tt_content",
        );

        // Child page owned by admin with zero group/everybody permissions: EDITOR may not see it.
        $this->add('pages', 'secretChild', [
            'title' => 'Secret Child Page',
            'doktype' => 1,
            'hidden' => 0,
            'perms_userid' => self::ADMIN,
            'perms_groupid' => 0,
            'perms_user' => 31,
            'perms_group' => 0,
            'perms_everybody' => 0,
        ], self::SECOND_STORAGE);
        // Content record on a table hidden via mod.web_list.hideTables.
        $this->add('tt_content', 'hiddenTableItem', ['header' => 'Hidden table item'], self::SECOND_STORAGE);

        $this->logIn(self::EDITOR);
        $this->saveExternalFilter('pages', 'title', 'contains', 'no-such-match', overview: true);
        $this->saveExternalFilter('tt_content', 'header', 'contains', 'no-such-match', overview: true);

        $withoutReadableChildren = $this->renderList(self::SECOND_STORAGE, ['displayMode' => 'grid']);
        self::assertNull(
            $withoutReadableChildren->text('[data-records-list-types-notice="saved-filters"]'),
            'The overview notice must neither reveal unreadable child pages nor list tables hidden from the record list.',
        );

        // Add a readable child page: now the saved overview filter on pages must be noticed even with zero matches.
        $this->logIn(self::ADMIN);
        $this->add('pages', 'publicChild', [
            'title' => 'Public Child Page',
            'doktype' => 1,
            'hidden' => 0,
            'perms_everybody' => 31,
        ], self::SECOND_STORAGE);

        $this->logIn(self::EDITOR);
        $this->saveExternalFilter('pages', 'title', 'contains', 'no-such-match', overview: true);
        $this->saveExternalFilter('tt_content', 'header', 'contains', 'no-such-match', overview: true);

        $withReadableChild = $this->renderList(self::SECOND_STORAGE, ['displayMode' => 'grid']);
        $linkedTables = $withReadableChild->attributeValues(
            '[data-records-list-types-notice="saved-filters"] a[data-records-list-types-saved-filter-table]',
            'data-records-list-types-saved-filter-table',
        );
        self::assertSame(['pages'], $linkedTables);
    }

    #[Test]
    public function classicListCompactFilterEditorsSetHasRecordsUsingPermissionAwareCheck(): void
    {
        $this->setPageTsConfig(
            self::SECOND_STORAGE,
            "mod.web_list.filters.provider = recordlist_filter\nmod.web_list.hideTables = tt_content",
        );

        // 1. Unreadable child page (owned by admin, no group/everybody perms).
        $this->add('pages', 'secretChild', [
            'title' => 'Secret Child Page',
            'doktype' => 1,
            'hidden' => 0,
            'perms_userid' => self::ADMIN,
            'perms_groupid' => 0,
            'perms_user' => 31,
            'perms_group' => 0,
            'perms_everybody' => 0,
        ], self::SECOND_STORAGE);
        // 2. Record on a table hidden via mod.web_list.hideTables.
        $this->add('tt_content', 'hiddenTableItem', ['header' => 'Hidden table item'], self::SECOND_STORAGE);
        // 3. Record that exists only in OTHER_WORKSPACE (not visible in LIVE).
        $this->switchWorkspace(self::OTHER_WORKSPACE);
        $this->add('sys_category', 'otherWsCategory', ['title' => 'Other workspace category'], self::SECOND_STORAGE);
        $this->switchWorkspace(self::LIVE);

        $this->logIn(self::EDITOR);
        $this->saveExternalFilter('pages', 'title', 'contains', 'no-such-match', overview: true);
        $this->saveExternalFilter('tt_content', 'header', 'contains', 'no-such-match', overview: true);
        $this->saveExternalFilter('sys_category', 'title', 'contains', 'no-such-match', overview: true);

        $beforeVisible = $this->renderList(self::SECOND_STORAGE, ['displayMode' => 'list']);
        self::assertSame(1, $beforeVisible->count('recordlist-filter-triggers'));

        $docBefore = \Dom\HTMLDocument::createFromString($beforeVisible->html, LIBXML_NOERROR);
        foreach (['pages', 'tt_content', 'sys_category'] as $tableName) {
            $editor = $docBefore->querySelector('recordlist-filter-editor[table="' . $tableName . '"]');
            self::assertNotNull($editor, 'Expected compact filter editor for ' . $tableName);
            self::assertTrue($editor->hasAttribute('compact'));
            self::assertNotSame('', (string)$editor->getAttribute('sheet-url'));
            self::assertNotSame('', (string)$editor->getAttribute('save-url'));
            self::assertNotSame('', (string)$editor->getAttribute('fields'));
            self::assertFalse(
                $editor->hasAttribute('has-records'),
                'Compact filter editor for ' . $tableName . ' must not carry has-records when no visible records exist.',
            );
        }

        // Now add a readable child page and a live category: pages and sys_category must carry has-records,
        // while tt_content remains hidden by hideTables and must stay without has-records.
        $this->logIn(self::ADMIN);
        $this->add('pages', 'publicChild', [
            'title' => 'Public Child Page',
            'doktype' => 1,
            'hidden' => 0,
            'perms_everybody' => 31,
        ], self::SECOND_STORAGE);
        $this->add('sys_category', 'liveCategory', ['title' => 'Live category'], self::SECOND_STORAGE);

        $this->logIn(self::EDITOR);
        $this->saveExternalFilter('pages', 'title', 'contains', 'no-such-match', overview: true);
        $this->saveExternalFilter('tt_content', 'header', 'contains', 'no-such-match', overview: true);
        $this->saveExternalFilter('sys_category', 'title', 'contains', 'no-such-match', overview: true);

        $afterVisible = $this->renderList(self::SECOND_STORAGE, ['displayMode' => 'list']);
        self::assertSame(1, $afterVisible->count('recordlist-filter-triggers'));
        $docAfter = \Dom\HTMLDocument::createFromString($afterVisible->html, LIBXML_NOERROR);

        $pagesEditor = $docAfter->querySelector('recordlist-filter-editor[table="pages"]');
        self::assertNotNull($pagesEditor);
        self::assertTrue($pagesEditor->hasAttribute('has-records'));

        $categoryEditor = $docAfter->querySelector('recordlist-filter-editor[table="sys_category"]');
        self::assertNotNull($categoryEditor);
        self::assertTrue($categoryEditor->hasAttribute('has-records'));

        $hiddenTableEditor = $docAfter->querySelector('recordlist-filter-editor[table="tt_content"]');
        self::assertNotNull($hiddenTableEditor);
        self::assertFalse($hiddenTableEditor->hasAttribute('has-records'));

        // Single-table classic List view keeps the non-compact editor working without has-records.
        $singleTable = $this->renderList(self::SECOND_STORAGE, ['displayMode' => 'list', 'table' => 'pages']);
        $docSingle = \Dom\HTMLDocument::createFromString($singleTable->html, LIBXML_NOERROR);
        $singleEditor = $docSingle->querySelector('recordlist-filter-editor[table="pages"]');
        self::assertNotNull($singleEditor);
        self::assertFalse($singleEditor->hasAttribute('compact'));
        self::assertFalse($singleEditor->hasAttribute('has-records'));
        self::assertNotSame('', (string)$singleEditor->getAttribute('sheet-url'));
    }

    #[Test]
    public function workspaceNoticeAppearsInWorkspaceOnlyWhenEnabledAndFilterInEffect(): void
    {
        $this->setPageTsConfig(self::STORAGE, 'mod.web_list.filters.provider = recordlist_filter');
        $this->add('tt_content', 'alpha', ['header' => 'Alpha story']);
        $this->saveExternalFilter('tt_content', 'header', 'contains', 'Alpha');

        // Absent in LIVE.
        $liveList = $this->renderList(self::STORAGE, ['table' => 'tt_content', 'displayMode' => 'grid']);
        self::assertNull($liveList->text('[data-records-list-types-notice="workspace"]'));

        // Present in workspace for single-table mode with a saved filter.
        $this->switchWorkspace(self::WORKSPACE);
        $wsSingleList = $this->renderList(self::STORAGE, ['table' => 'tt_content', 'displayMode' => 'grid']);
        $workspaceNotice = $wsSingleList->text('[data-records-list-types-notice="workspace"]');
        self::assertNotNull($workspaceNotice);
        self::assertStringContainsString('live values', $workspaceNotice);

        // Absent in all-tables mode when the saved filter lacks the overview flag.
        $wsAllWithoutOverview = $this->renderList(self::STORAGE, ['displayMode' => 'grid']);
        self::assertNull($wsAllWithoutOverview->text('[data-records-list-types-notice="workspace"]'));

        // Present in all-tables mode once the overview flag is set.
        $this->saveExternalFilter('tt_content', 'header', 'contains', 'Alpha', overview: true);
        $wsAllWithOverview = $this->renderList(self::STORAGE, ['displayMode' => 'list']);
        self::assertNotNull($wsAllWithOverview->text('[data-records-list-types-notice="workspace"]'));

        // Suppressed when workspaceNotice = 0.
        $this->setPageTsConfig(
            self::STORAGE,
            "mod.web_list.filters.provider = recordlist_filter\nmod.web_list.filters.recordlistFilter.workspaceNotice = 0",
        );
        $wsSuppressed = $this->renderList(self::STORAGE, ['table' => 'tt_content', 'displayMode' => 'grid']);
        self::assertNull($wsSuppressed->text('[data-records-list-types-notice="workspace"]'));
    }

    #[Test]
    public function emptyStateReportsFilteredWhenRecordlistFilterMatchesNothing(): void
    {
        $this->setPageTsConfig(self::STORAGE, 'mod.web_list.filters.provider = recordlist_filter');
        $this->add('tt_content', 'alpha', ['header' => 'Alpha story']);
        $this->saveExternalFilter('tt_content', 'header', 'contains', 'no-such-match');

        $list = $this->renderList(self::STORAGE, ['table' => 'tt_content', 'displayMode' => 'grid']);

        self::assertSame([], $this->listed($list, 'tt_content'));
        self::assertSame('No records match the current filters.', $list->emptyMessage());
        self::assertNull($list->emptyResetUrl());
    }

    #[Test]
    public function editorAttributesAddPageIdToSaveUrlAndRespectHideAddonNote(): void
    {
        $this->setPageTsConfig(self::STORAGE, 'mod.web_list.filters.provider = recordlist_filter');
        $this->add('tt_content', 'alpha', ['header' => 'Alpha story']);

        $defaultList = $this->renderList(self::STORAGE, ['table' => 'tt_content', 'displayMode' => 'grid']);
        $saveUrls = $defaultList->attributeValues('recordlist-filter-editor', 'save-url');
        self::assertCount(1, $saveUrls);
        $saveQuery = RenderedRecordList::queryOf($saveUrls[0]);
        self::assertSame((string)self::STORAGE, (string)($saveQuery['id'] ?? ''));

        $premiumUrls = $defaultList->attributeValues('recordlist-filter-editor', 'premium-url');
        self::assertCount(1, $premiumUrls);
        self::assertStringContainsString('ringer.it', $premiumUrls[0]);

        $this->setPageTsConfig(
            self::STORAGE,
            "mod.web_list.filters.provider = recordlist_filter\nmod.web_list.filters.recordlistFilter.hideAddonNote = 1",
        );
        $hiddenList = $this->renderList(self::STORAGE, ['table' => 'tt_content', 'displayMode' => 'grid']);
        self::assertSame([], $hiddenList->attributeValues('recordlist-filter-editor', 'premium-url'));
        self::assertStringNotContainsString('ringer.it', $hiddenList->html);
    }

    #[Test]
    #[DataProvider('guardedRoutesProvider')]
    public function routeGuardMiddlewareEnforcesProviderAndPageAccess(string $routeIdentifier, string $method): void
    {
        $stack = $this->get(MiddlewareStackResolver::class)->resolve('backend')->getArrayCopy();
        self::assertArrayHasKey('webconsulting/records-list-types/recordlist-filter-route-guard', $stack);

        $middleware = $this->get(RecordlistFilterRouteGuardMiddleware::class);
        $passThrough = new class implements RequestHandlerInterface {
            public int $calls = 0;

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->calls++;
                return new Response(statusCode: 200);
            }
        };

        // 1. Default native provider -> 403.
        $responseNative = $middleware->process($this->createRouteRequest($routeIdentifier, $method, ['id' => self::STORAGE]), $passThrough);
        self::assertSame(403, $responseNative->getStatusCode());
        self::assertSame(0, $passThrough->calls);

        // 2. Enabled on STORAGE, ADMIN on STORAGE -> 200 pass-through.
        $this->setPageTsConfig(self::STORAGE, 'mod.web_list.filters.provider = recordlist_filter');
        $responseAllowedAdmin = $middleware->process($this->createRouteRequest($routeIdentifier, $method, ['id' => self::STORAGE]), $passThrough);
        self::assertSame(200, $responseAllowedAdmin->getStatusCode());
        self::assertSame(1, $passThrough->calls);

        // 3. Missing id -> 403.
        $responseMissingId = $middleware->process($this->createRouteRequest($routeIdentifier, $method, []), $passThrough);
        self::assertSame(403, $responseMissingId->getStatusCode());
        self::assertSame(1, $passThrough->calls);

        // 4. Page 0 as ADMIN when User TSconfig enables recordlist_filter -> 200.
        $this->setUserTsConfig(self::ADMIN, 'page.mod.web_list.filters.provider = recordlist_filter');
        $this->logIn(self::ADMIN);
        $responseRootAdmin = $middleware->process($this->createRouteRequest($routeIdentifier, $method, ['id' => 0]), $passThrough);
        self::assertSame(200, $responseRootAdmin->getStatusCode());
        self::assertSame(2, $passThrough->calls);

        // 5. EDITOR on readable STORAGE with recordlist_filter -> 200.
        $this->setPageTsConfig(self::RESTRICTED_STORAGE, 'mod.web_list.filters.provider = recordlist_filter');
        $this->setUserTsConfig(self::EDITOR, 'page.mod.web_list.filters.provider = recordlist_filter');
        $this->logIn(self::EDITOR);
        $responseAllowedEditor = $middleware->process($this->createRouteRequest($routeIdentifier, $method, ['id' => self::STORAGE]), $passThrough);
        self::assertSame(200, $responseAllowedEditor->getStatusCode());
        self::assertSame(3, $passThrough->calls);

        // 6. EDITOR on unreadable RESTRICTED_STORAGE -> 403.
        $responseUnreadable = $middleware->process($this->createRouteRequest($routeIdentifier, $method, ['id' => self::RESTRICTED_STORAGE]), $passThrough);
        self::assertSame(403, $responseUnreadable->getStatusCode());
        self::assertSame(3, $passThrough->calls);

        // 7. EDITOR on SECOND_STORAGE outside web mount (despite perms_group=31) -> 403.
        $this->setPageTsConfig(self::SECOND_STORAGE, 'mod.web_list.filters.provider = recordlist_filter');
        $this->connection('be_groups')->update('be_groups', ['db_mountpoints' => (string)self::STORAGE], ['uid' => 1]);
        $this->logIn(self::EDITOR);
        $responseOutsideMount = $middleware->process($this->createRouteRequest($routeIdentifier, $method, ['id' => self::SECOND_STORAGE]), $passThrough);
        self::assertSame(403, $responseOutsideMount->getStatusCode());
        self::assertSame(3, $passThrough->calls);

        // 8. EDITOR on page 0 (even with User TSconfig enabling recordlist_filter) -> 403.
        $responseRootEditor = $middleware->process($this->createRouteRequest($routeIdentifier, $method, ['id' => 0]), $passThrough);
        self::assertSame(403, $responseRootEditor->getStatusCode());
        self::assertSame(3, $passThrough->calls);

        // 9. EDITOR without Records module access -> 403 even on readable STORAGE.
        $this->connection('be_groups')->update('be_groups', ['db_mountpoints' => (string)self::ROOT_PAGE, 'groupMods' => ''], ['uid' => 1]);
        $this->logIn(self::EDITOR);
        $responseNoModuleAccess = $middleware->process($this->createRouteRequest($routeIdentifier, $method, ['id' => self::STORAGE]), $passThrough);
        self::assertSame(403, $responseNoModuleAccess->getStatusCode());
        self::assertSame(3, $passThrough->calls);

        // 10. Body-only page id (missing from query string) -> 403 even for admin.
        $this->logIn(self::ADMIN);
        $responseBodyOnlyId = $middleware->process(
            $this->createRouteRequest($routeIdentifier, 'POST', [], ['id' => self::STORAGE]),
            $passThrough,
        );
        self::assertSame(403, $responseBodyOnlyId->getStatusCode());
        self::assertSame(3, $passThrough->calls);

        // 11. Unrelated route is untouched -> 200.
        $responseOther = $middleware->process($this->createRouteRequest('records', 'GET', ['id' => self::RESTRICTED_STORAGE]), $passThrough);
        self::assertSame(200, $responseOther->getStatusCode());
        self::assertSame(4, $passThrough->calls);
    }

    #[Test]
    public function foreignWorkspacePageVersionIsRejectedAcrossRouteGuardRenderGateAndApplyGate(): void
    {
        $this->setPageTsConfig(self::STORAGE, 'mod.web_list.filters.provider = recordlist_filter');
        $this->add('tt_content', 'alpha', ['header' => 'Alpha story'], self::STORAGE);

        // Create physical workspace page versions of STORAGE in OTHER_WORKSPACE (2) and WORKSPACE (1).
        $this->switchWorkspace(self::OTHER_WORKSPACE);
        $this->modifyRecord('pages', self::STORAGE, ['title' => 'Storage in WS2']);
        $ws2Rows = $this->rawRows('pages', 't3ver_oid = ' . self::STORAGE . ' AND t3ver_wsid = ' . self::OTHER_WORKSPACE);
        self::assertCount(1, $ws2Rows);
        $ws2VersionUid = (int)$ws2Rows[0]['uid'];

        $this->switchWorkspace(self::WORKSPACE);
        $this->modifyRecord('pages', self::STORAGE, ['title' => 'Storage in WS1']);
        $ws1Rows = $this->rawRows('pages', 't3ver_oid = ' . self::STORAGE . ' AND t3ver_wsid = ' . self::WORKSPACE);
        self::assertCount(1, $ws1Rows);
        $ws1VersionUid = (int)$ws1Rows[0]['uid'];

        $middleware = $this->get(RecordlistFilterRouteGuardMiddleware::class);
        $applyGate = $this->get(RecordlistFilterApplyGate::class);
        $connectionPool = $this->get(ConnectionPool::class);
        $passThrough = new class implements RequestHandlerInterface {
            public int $calls = 0;
            public ?string $lastId = null;

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->calls++;
                $id = $request->getQueryParams()['id'] ?? null;
                $this->lastId = is_scalar($id) ? (string)$id : null;
                return new Response(statusCode: 200);
            }
        };

        $assertApplyGateApplies = function (int $targetPageId, bool $expectedApplied) use ($applyGate, $connectionPool): void {
            $queryBuilder = $connectionPool->getQueryBuilderForTable('tt_content');
            $queryBuilder->select('uid')->from('tt_content');
            $sqlBefore = $queryBuilder->getSQL();
            $dbList = GeneralUtility::makeInstance(DatabaseRecordList::class);
            $event = new ModifyDatabaseQueryForRecordListingEvent(
                $queryBuilder,
                'tt_content',
                $targetPageId,
                ['uid'],
                0,
                20,
                $dbList,
            );
            $GLOBALS['TYPO3_REQUEST'] = $this->createListRequest($targetPageId, ['table' => 'tt_content']);
            $applyGate($event);
            if ($expectedApplied) {
                self::assertNotSame($sqlBefore, $queryBuilder->getSQL());
            } else {
                self::assertSame($sqlBefore, $queryBuilder->getSQL());
            }
        };

        // 1. In LIVE, page version UIDs from ANY workspace must be rejected by the route guard,
        //    the render gate, and the apply gate for both editor and admin.
        $this->switchWorkspace(self::LIVE);
        foreach ([self::EDITOR, self::ADMIN] as $userUid) {
            $this->logIn($userUid);
            $this->switchWorkspace(self::LIVE);
            $this->saveExternalFilter('tt_content', 'header', 'contains', 'Alpha', overview: true);

            foreach ([$ws2VersionUid, $ws1VersionUid] as $foreignVersionUid) {
                foreach (['recordlist_filter_sheet' => 'GET', 'ajax_recordlist_filter_save' => 'POST'] as $routeId => $method) {
                    $callsBefore = $passThrough->calls;
                    $response = $middleware->process(
                        $this->createRouteRequest($routeId, $method, ['id' => $foreignVersionUid]),
                        $passThrough,
                    );
                    self::assertSame(
                        403,
                        $response->getStatusCode(),
                        sprintf('Route %s must reject foreign page version %d in LIVE for user %d.', $routeId, $foreignVersionUid, $userUid),
                    );
                    self::assertSame($callsBefore, $passThrough->calls);
                }

                // Apply gate must not apply saved filters for a foreign page version.
                $assertApplyGateApplies($foreignVersionUid, false);

                // Render gate must suppress filter elements/notices in both classic List and Grid views.
                foreach (['list', 'grid'] as $mode) {
                    $rendered = $this->renderList($foreignVersionUid, ['table' => 'tt_content', 'displayMode' => $mode]);
                    self::assertSame(0, $rendered->count('recordlist-filter-editor'));
                    self::assertSame(0, $rendered->count('recordlist-filter-triggers'));
                    self::assertNull($rendered->text('[data-records-list-types-notice="saved-filters"]'));
                    self::assertNull($rendered->text('[data-records-list-types-notice="workspace"]'));
                }
            }
        }

        // 2. In WORKSPACE (1), OTHER_WORKSPACE's page version is still rejected, while WORKSPACE's own
        //    version resolves to STORAGE and works with the canonical live page id.
        $this->logIn(self::EDITOR);
        $this->switchWorkspace(self::WORKSPACE);
        $this->saveExternalFilter('tt_content', 'header', 'contains', 'Alpha', overview: true);

        $callsBefore = $passThrough->calls;
        $ws2Response = $middleware->process(
            $this->createRouteRequest('recordlist_filter_sheet', 'GET', ['id' => $ws2VersionUid]),
            $passThrough,
        );
        self::assertSame(403, $ws2Response->getStatusCode());
        self::assertSame($callsBefore, $passThrough->calls);
        $assertApplyGateApplies($ws2VersionUid, false);

        $ws2List = $this->renderList($ws2VersionUid, ['table' => 'tt_content', 'displayMode' => 'list']);
        self::assertSame(0, $ws2List->count('recordlist-filter-editor'));
        self::assertNull($ws2List->text('[data-records-list-types-notice="workspace"]'));

        $ws1Response = $middleware->process(
            $this->createRouteRequest('recordlist_filter_sheet', 'GET', ['id' => $ws1VersionUid]),
            $passThrough,
        );
        self::assertSame(200, $ws1Response->getStatusCode());
        self::assertSame($callsBefore + 1, $passThrough->calls);
        self::assertSame((string)self::STORAGE, $passThrough->lastId);
        $assertApplyGateApplies($ws1VersionUid, true);

        $ws1List = $this->renderList($ws1VersionUid, ['table' => 'tt_content', 'displayMode' => 'list']);
        self::assertSame(1, $ws1List->count('recordlist-filter-editor'));
        $saveUrls = $ws1List->attributeValues('recordlist-filter-editor', 'save-url');
        self::assertCount(1, $saveUrls);
        self::assertSame((string)self::STORAGE, (string)(RenderedRecordList::queryOf($saveUrls[0])['id'] ?? ''));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function guardedRoutesProvider(): iterable
    {
        yield 'sheet route' => ['recordlist_filter_sheet', 'GET'];
        yield 'save ajax route' => ['ajax_recordlist_filter_save', 'POST'];
    }

    #[Test]
    #[DataProvider('viewModes')]
    public function inaccessiblePageNeverRendersRecordlistFilterEditorOrNotices(string $viewMode): void
    {
        $this->setPageTsConfig(self::RESTRICTED_STORAGE, 'mod.web_list.filters.provider = recordlist_filter');
        $this->setUserTsConfig(self::EDITOR, 'page.mod.web_list.filters.provider = recordlist_filter');
        $this->add('tt_content', 'secret', ['header' => 'Restricted content'], self::RESTRICTED_STORAGE);

        $this->logIn(self::EDITOR);
        $this->saveExternalFilter('tt_content', 'header', 'contains', 'Restricted', overview: true);

        // Non-admin on page 0 (root): PageContext is not accessible.
        $rootSingle = $this->renderList(0, ['table' => 'tt_content', 'displayMode' => $viewMode]);
        self::assertSame(0, $rootSingle->count('recordlist-filter-editor'));
        self::assertSame(0, $rootSingle->count('recordlist-filter-triggers'));
        self::assertNull($rootSingle->text('[data-records-list-types-notice="saved-filters"]'));

        // Non-admin on restricted page (single-table and all-tables).
        $restrictedSingle = $this->renderList(self::RESTRICTED_STORAGE, ['table' => 'tt_content', 'displayMode' => $viewMode]);
        self::assertSame(0, $restrictedSingle->count('recordlist-filter-editor'));
        self::assertSame(0, $restrictedSingle->count('recordlist-filter-triggers'));

        $restrictedAll = $this->renderList(self::RESTRICTED_STORAGE, ['displayMode' => $viewMode]);
        self::assertSame(0, $restrictedAll->count('recordlist-filter-editor'));
        self::assertSame(0, $restrictedAll->count('recordlist-filter-triggers'));
        self::assertNull($restrictedAll->text('[data-records-list-types-notice="saved-filters"]'));
    }

    #[Test]
    public function mismatchedQueryAndBodyPageIdsAlwaysFollowAccessiblePageContext(): void
    {
        // STORAGE uses native provider; SECOND_STORAGE uses recordlist_filter.
        $this->setPageTsConfig(self::STORAGE, 'mod.web_list.filters.provider = native');
        $this->setPageTsConfig(self::SECOND_STORAGE, 'mod.web_list.filters.provider = recordlist_filter');
        $this->add('tt_content', 'storageItem', ['header' => 'Storage item'], self::STORAGE);

        $this->logIn(self::EDITOR);

        // 1. PageContext is RESTRICTED_STORAGE (inaccessible), while POST body tries to pass accessible SECOND_STORAGE.
        $inaccessibleList = $this->renderList(
            self::RESTRICTED_STORAGE,
            ['table' => 'tt_content', 'displayMode' => 'list'],
            ['id' => self::SECOND_STORAGE],
        );
        self::assertSame(0, $inaccessibleList->count('recordlist-filter-editor'));
        self::assertSame(0, $inaccessibleList->count('recordlist-filter-triggers'));

        // 2. PageContext is STORAGE (accessible, native), while POST body tries to pass SECOND_STORAGE (recordlist_filter).
        $nativeList = $this->renderList(
            self::STORAGE,
            ['table' => 'tt_content', 'displayMode' => 'list'],
            ['id' => self::SECOND_STORAGE],
        );
        self::assertSame(0, $nativeList->count('recordlist-filter-editor'));
        self::assertSame(0, $nativeList->count('recordlist-filter-triggers'));
    }

    #[Test]
    public function queryAdminModuleIsHiddenFromMenuByDefaultAndCanBeRestored(): void
    {
        $moduleProvider = $this->get(ModuleProvider::class);
        self::assertTrue($moduleProvider->isModuleRegistered('system_database_recordlist_query'));

        $defaultMenuIdentifiers = $this->collectMenuModuleIdentifiers(
            $moduleProvider->getModulesForModuleMenu($this->backendUser()),
        );
        self::assertNotContains(
            'system_database_recordlist_query',
            $defaultMenuIdentifiers,
            'The Query records admin module must be hidden from the menu by default.',
        );

        $this->setUserTsConfig(self::ADMIN, 'options.hideModules := removeFromList(system_database_recordlist_query)');
        $this->logIn(self::ADMIN);

        $restoredMenuIdentifiers = $this->collectMenuModuleIdentifiers(
            $moduleProvider->getModulesForModuleMenu($this->backendUser()),
        );
        self::assertContains(
            'system_database_recordlist_query',
            $restoredMenuIdentifiers,
            'User TSconfig removeFromList must restore the Query records module in the menu.',
        );
    }

    #[Test]
    public function editorRootSearchAppliesSavedRecordlistFilter(): void
    {
        $this->setUserTsConfig(self::EDITOR, 'page.mod.web_list.filters.provider = recordlist_filter');
        $this->add('tt_content', 'alpha', ['header' => 'RootSearch Alpha']);
        $this->add('tt_content', 'beta', ['header' => 'RootSearch Beta']);

        $this->logIn(self::EDITOR);
        $this->saveExternalFilter('tt_content', 'header', 'contains', 'Beta', overview: true);

        $list = $this->renderList(0, [
            'displayMode' => 'grid',
            'table' => 'tt_content',
            'searchTerm' => 'RootSearch',
            'search_levels' => -1,
        ]);

        $this->assertListedAndCounted(['beta'], $list, 'tt_content');
    }

    /**
     * @param array<string, ModuleInterface> $modules
     * @return list<string>
     */
    private function collectMenuModuleIdentifiers(array $modules): array
    {
        $identifiers = [];
        foreach ($modules as $module) {
            $identifiers[] = $module->getIdentifier();
            if ($module->hasSubModules()) {
                $identifiers = array_merge($identifiers, $this->collectMenuModuleIdentifiers($module->getSubModules()));
            }
        }

        return $identifiers;
    }

    private function saveExternalFilter(
        string $table,
        string $field,
        string $operator,
        string $value,
        bool $overview = false,
    ): void {
        $backendUser = $this->backendUser();
        $stored = is_array($backendUser->uc['recordlist_filter'] ?? null) ? $backendUser->uc['recordlist_filter'] : [];
        $stored[$table] = [
            'condition' => 'AND',
            'not' => false,
            'overview' => $overview,
            'rules' => [
                [
                    'field' => $field,
                    'operator' => $operator,
                    'value' => $value,
                ],
            ],
        ];
        $backendUser->uc['recordlist_filter'] = $stored;
    }

    private function setUserTsConfig(int $userUid, string $tsConfig): void
    {
        $this->connection('be_users')->update('be_users', ['TSconfig' => $tsConfig], ['uid' => $userUid]);
        $this->get(CacheManager::class)->getCache('runtime')->flush();
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed>|null $body
     */
    private function createRouteRequest(
        string $routeIdentifier,
        string $method,
        array $query,
        ?array $body = null,
    ): ServerRequestInterface {
        $symfonyRoute = $this->get(Router::class)->getRoute($routeIdentifier);
        self::assertInstanceOf(SymfonyRoute::class, $symfonyRoute);
        $route = Route::fromSymfonyRoute($symfonyRoute, $routeIdentifier);

        $request = (new ServerRequest('https://example.test/typo3' . $route->getPath(), $method))
            ->withQueryParams($query)
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE)
            ->withAttribute('route', $route);

        if ($body !== null) {
            $request = $request->withParsedBody($body);
        }

        return $request;
    }
}
