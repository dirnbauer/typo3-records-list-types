<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Tests\Functional\Filter;

use GeorgRinger\RecordlistFilter\EventListener\ApplyFilter;
use GeorgRinger\RecordlistFilter\EventListener\RenderFilter;
use PHPUnit\Framework\Attributes\CoversClass;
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
    public function providerSelectionEditorAttributesAndEmptyStateWorkAcrossViewsAndConfigSources(): void
    {
        // Listener identifiers resolve to the provider gates.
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

        $this->add('tt_content', 'alpha', ['header' => 'Alpha story']);
        $this->add('tt_content', 'beta', ['header' => 'Beta story']);
        $this->saveExternalFilter('tt_content', 'header', 'contains', 'Beta', overview: true);

        // 1. Default native provider suppresses recordlist_filter.
        $native = $this->renderList(self::STORAGE, self::listQuery('tt_content', 'list', ['title' => 'Alpha']));
        $this->assertListedAndCounted(['alpha'], $native, 'tt_content');
        self::assertTrue($native->hasFilterPanel());
        self::assertSame(0, $native->count('recordlist-filter-editor'));
        self::assertSame(0, $native->count('recordlist-filter-triggers'));

        // 2. recordlist_filter provider works across all 4 views, ignores native params, and sets save-url/premium-url.
        $this->setPageTsConfig(self::STORAGE, 'mod.web_list.filters.provider = recordlist_filter');
        foreach (['list', 'grid', 'compact', 'teaser'] as $viewMode) {
            $ext = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['title' => 'Alpha']));
            $this->assertListedAndCounted(['beta'], $ext, 'tt_content', $viewMode);
            self::assertFalse($ext->hasFilterPanel(), 'Native filter panel must be off (' . $viewMode . ').');
            self::assertStringNotContainsString('Show filters', $ext->html);
            self::assertSame(1, $ext->count('recordlist-filter-editor'));
        }

        // Editor attributes: save-url carries page id, premium-url present by default and hidden when hideAddonNote = 1.
        $defaultEditor = $this->renderList(self::STORAGE, ['table' => 'tt_content', 'displayMode' => 'grid']);
        $saveUrls = $defaultEditor->attributeValues('recordlist-filter-editor', 'save-url');
        self::assertCount(1, $saveUrls);
        self::assertSame((string)self::STORAGE, (string)(RenderedRecordList::queryOf($saveUrls[0])['id'] ?? ''));
        $premiumUrls = $defaultEditor->attributeValues('recordlist-filter-editor', 'premium-url');
        self::assertCount(1, $premiumUrls);
        self::assertStringContainsString('ringer.it', $premiumUrls[0]);

        $this->setPageTsConfig(
            self::STORAGE,
            "mod.web_list.filters.provider = recordlist_filter\nmod.web_list.filters.recordlistFilter.hideAddonNote = 1",
        );
        $hiddenAddon = $this->renderList(self::STORAGE, ['table' => 'tt_content', 'displayMode' => 'grid']);
        self::assertSame([], $hiddenAddon->attributeValues('recordlist-filter-editor', 'premium-url'));
        self::assertStringNotContainsString('ringer.it', $hiddenAddon->html);

        // 3. Empty state reports filtered with null resetUrl when external filter matches nothing.
        $this->saveExternalFilter('tt_content', 'header', 'contains', 'no-such-match');
        $empty = $this->renderList(self::STORAGE, ['table' => 'tt_content', 'displayMode' => 'grid']);
        self::assertSame([], $this->listed($empty, 'tt_content'));
        self::assertSame('No records match the current filters.', $empty->emptyMessage());
        self::assertNull($empty->emptyResetUrl());

        // 4. auto selects recordlist_filter when loaded; enabled = 0 disables both providers.
        $this->saveExternalFilter('tt_content', 'header', 'contains', 'Beta', overview: true);
        $this->setPageTsConfig(self::STORAGE, 'mod.web_list.filters.provider = auto');
        $auto = $this->renderList(self::STORAGE, ['table' => 'tt_content', 'displayMode' => 'grid']);
        $this->assertListedAndCounted(['beta'], $auto, 'tt_content');
        self::assertSame(1, $auto->count('recordlist-filter-editor'));

        $this->setPageTsConfig(self::STORAGE, "mod.web_list.filters.enabled = 0\nmod.web_list.filters.provider = recordlist_filter");
        $disabled = $this->renderList(self::STORAGE, self::listQuery('tt_content', 'grid', ['title' => 'Alpha']));
        $this->assertListedAndCounted(['alpha', 'beta'], $disabled, 'tt_content');
        self::assertFalse($disabled->hasFilterPanel());
        self::assertSame(0, $disabled->count('recordlist-filter-editor'));

        // 5. User TSconfig overrides Page TSconfig provider.
        $this->setPageTsConfig(self::STORAGE, 'mod.web_list.filters.provider = native');
        $this->setUserTsConfig(self::EDITOR, 'page.mod.web_list.filters.provider = recordlist_filter');
        $this->logIn(self::EDITOR);
        $this->saveExternalFilter('tt_content', 'header', 'contains', 'Beta');
        $override = $this->renderList(self::STORAGE, ['table' => 'tt_content', 'displayMode' => 'compact']);
        $this->assertListedAndCounted(['beta'], $override, 'tt_content');
        self::assertSame(1, $override->count('recordlist-filter-editor'));
        self::assertFalse($override->hasFilterPanel());
    }

    #[Test]
    public function allTablesAlternativeViewShowsNoticeWithLinksForMatchingAndZeroMatchTablesOnly(): void
    {
        $this->setPageTsConfig(self::STORAGE, 'mod.web_list.filters.provider = recordlist_filter');
        $this->add('tt_content', 'alpha', ['header' => 'Alpha story']);
        $this->add(self::ITEM_TABLE, 'item', ['title' => 'Matching item']);
        $this->add('fe_groups', 'group', ['title' => 'Restricted group']);

        $this->logIn(self::EDITOR);
        $this->saveExternalFilter('tt_content', 'header', 'contains', 'no-such-match', overview: true);
        $this->saveExternalFilter(self::ITEM_TABLE, 'title', 'contains', 'Matching', overview: true);
        $this->saveExternalFilter('fe_users', 'username', 'contains', 'alice', overview: true);
        $this->saveExternalFilter('fe_groups', 'title', 'contains', 'Restricted', overview: true);

        $list = $this->renderList(self::STORAGE, ['displayMode' => 'grid']);

        self::assertSame(0, $list->count('recordlist-filter-triggers'));
        self::assertSame(0, $list->count('recordlist-filter-editor'));
        self::assertFalse($list->hasTable('tt_content'));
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
        $this->add('tt_content', 'hiddenTableItem', ['header' => 'Hidden table item'], self::SECOND_STORAGE);

        $this->logIn(self::EDITOR);
        $this->saveExternalFilter('pages', 'title', 'contains', 'no-such-match', overview: true);
        $this->saveExternalFilter('tt_content', 'header', 'contains', 'no-such-match', overview: true);

        $withoutReadableChildren = $this->renderList(self::SECOND_STORAGE, ['displayMode' => 'grid']);
        self::assertNull($withoutReadableChildren->text('[data-records-list-types-notice="saved-filters"]'));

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
        self::assertSame(
            ['pages'],
            $withReadableChild->attributeValues(
                '[data-records-list-types-notice="saved-filters"] a[data-records-list-types-saved-filter-table]',
                'data-records-list-types-saved-filter-table',
            ),
        );
    }

    #[Test]
    public function classicListCompactFilterEditorsSetHasRecordsUsingPermissionAwareCheck(): void
    {
        $this->setPageTsConfig(
            self::SECOND_STORAGE,
            "mod.web_list.filters.provider = recordlist_filter\nmod.web_list.hideTables = tt_content",
        );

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
        $this->add('tt_content', 'hiddenTableItem', ['header' => 'Hidden table item'], self::SECOND_STORAGE);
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
            self::assertNotNull($editor);
            self::assertTrue($editor->hasAttribute('compact'));
            self::assertNotSame('', (string)$editor->getAttribute('sheet-url'));
            self::assertNotSame('', (string)$editor->getAttribute('save-url'));
            self::assertNotSame('', (string)$editor->getAttribute('fields'));
            self::assertFalse($editor->hasAttribute('has-records'));
        }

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
        $docAfter = \Dom\HTMLDocument::createFromString($afterVisible->html, LIBXML_NOERROR);
        self::assertTrue($docAfter->querySelector('recordlist-filter-editor[table="pages"]')?->hasAttribute('has-records') ?? false);
        self::assertTrue($docAfter->querySelector('recordlist-filter-editor[table="sys_category"]')?->hasAttribute('has-records') ?? false);
        self::assertFalse($docAfter->querySelector('recordlist-filter-editor[table="tt_content"]')?->hasAttribute('has-records') ?? true);

        $singleTable = $this->renderList(self::SECOND_STORAGE, ['displayMode' => 'list', 'table' => 'pages']);
        $singleEditor = \Dom\HTMLDocument::createFromString($singleTable->html, LIBXML_NOERROR)->querySelector('recordlist-filter-editor[table="pages"]');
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

        $liveList = $this->renderList(self::STORAGE, ['table' => 'tt_content', 'displayMode' => 'grid']);
        self::assertNull($liveList->text('[data-records-list-types-notice="workspace"]'));

        $this->switchWorkspace(self::WORKSPACE);
        $wsSingleList = $this->renderList(self::STORAGE, ['table' => 'tt_content', 'displayMode' => 'grid']);
        $workspaceNotice = $wsSingleList->text('[data-records-list-types-notice="workspace"]');
        self::assertNotNull($workspaceNotice);
        self::assertStringContainsString('live values', $workspaceNotice);

        $wsAllWithoutOverview = $this->renderList(self::STORAGE, ['displayMode' => 'grid']);
        self::assertNull($wsAllWithoutOverview->text('[data-records-list-types-notice="workspace"]'));

        $this->saveExternalFilter('tt_content', 'header', 'contains', 'Alpha', overview: true);
        $wsAllWithOverview = $this->renderList(self::STORAGE, ['displayMode' => 'list']);
        self::assertNotNull($wsAllWithOverview->text('[data-records-list-types-notice="workspace"]'));

        $this->setPageTsConfig(
            self::STORAGE,
            "mod.web_list.filters.provider = recordlist_filter\nmod.web_list.filters.recordlistFilter.workspaceNotice = 0",
        );
        $wsSuppressed = $this->renderList(self::STORAGE, ['table' => 'tt_content', 'displayMode' => 'grid']);
        self::assertNull($wsSuppressed->text('[data-records-list-types-notice="workspace"]'));
    }

    #[Test]
    public function routeGuardMiddlewareEnforcesProviderAndPageAccessAcrossGuardedRoutes(): void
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

        $routes = ['recordlist_filter_sheet' => 'GET', 'ajax_recordlist_filter_save' => 'POST'];
        $assertAllRoutes = function (array $query, int $expectedStatus, ?array $body = null, ?string $forceMethod = null) use ($routes, $middleware, $passThrough): void {
            foreach ($routes as $routeIdentifier => $method) {
                $callsBefore = $passThrough->calls;
                $response = $middleware->process(
                    $this->createRouteRequest($routeIdentifier, $forceMethod ?? $method, $query, $body),
                    $passThrough,
                );
                self::assertSame($expectedStatus, $response->getStatusCode(), $routeIdentifier);
                self::assertSame($callsBefore + ($expectedStatus === 200 ? 1 : 0), $passThrough->calls, $routeIdentifier);
            }
        };

        // 1. Default native provider -> 403.
        $assertAllRoutes(['id' => self::STORAGE], 403);

        // 2. Enabled on STORAGE, ADMIN on STORAGE -> 200; missing id -> 403; body-only id -> 403.
        $this->setPageTsConfig(self::STORAGE, 'mod.web_list.filters.provider = recordlist_filter');
        $assertAllRoutes(['id' => self::STORAGE], 200);
        $assertAllRoutes([], 403);
        $assertAllRoutes([], 403, ['id' => self::STORAGE], 'POST');

        // 3. Page 0 as ADMIN when User TSconfig enables recordlist_filter -> 200.
        $this->setUserTsConfig(self::ADMIN, 'page.mod.web_list.filters.provider = recordlist_filter');
        $this->logIn(self::ADMIN);
        $assertAllRoutes(['id' => 0], 200);

        // 4. EDITOR: readable STORAGE -> 200, unreadable RESTRICTED_STORAGE -> 403.
        $this->setPageTsConfig(self::RESTRICTED_STORAGE, 'mod.web_list.filters.provider = recordlist_filter');
        $this->setUserTsConfig(self::EDITOR, 'page.mod.web_list.filters.provider = recordlist_filter');
        $this->logIn(self::EDITOR);
        $assertAllRoutes(['id' => self::STORAGE], 200);
        $assertAllRoutes(['id' => self::RESTRICTED_STORAGE], 403);

        // 5. EDITOR outside web mount -> 403; page 0 -> 403.
        $this->setPageTsConfig(self::SECOND_STORAGE, 'mod.web_list.filters.provider = recordlist_filter');
        $this->connection('be_groups')->update('be_groups', ['db_mountpoints' => (string)self::STORAGE], ['uid' => 1]);
        $this->logIn(self::EDITOR);
        $assertAllRoutes(['id' => self::SECOND_STORAGE], 403);
        $assertAllRoutes(['id' => 0], 403);

        // 6. EDITOR without Records module access -> 403 even on readable STORAGE.
        $this->connection('be_groups')->update('be_groups', ['db_mountpoints' => (string)self::ROOT_PAGE, 'groupMods' => ''], ['uid' => 1]);
        $this->logIn(self::EDITOR);
        $assertAllRoutes(['id' => self::STORAGE], 403);

        // 7. Unrelated route is untouched -> 200.
        $callsBefore = $passThrough->calls;
        $responseOther = $middleware->process($this->createRouteRequest('records', 'GET', ['id' => self::RESTRICTED_STORAGE]), $passThrough);
        self::assertSame(200, $responseOther->getStatusCode());
        self::assertSame($callsBefore + 1, $passThrough->calls);
    }

    #[Test]
    public function foreignWorkspacePageVersionIsRejectedAcrossRouteGuardRenderGateAndApplyGate(): void
    {
        $this->setPageTsConfig(self::STORAGE, 'mod.web_list.filters.provider = recordlist_filter');
        $this->add('tt_content', 'alpha', ['header' => 'Alpha story'], self::STORAGE);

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

        // 1. In LIVE, page version UIDs from any workspace are rejected across all three gates.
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
                    self::assertSame(403, $response->getStatusCode());
                    self::assertSame($callsBefore, $passThrough->calls);
                }

                $assertApplyGateApplies($foreignVersionUid, false);

                foreach (['list', 'grid'] as $mode) {
                    $rendered = $this->renderList($foreignVersionUid, ['table' => 'tt_content', 'displayMode' => $mode]);
                    self::assertSame(0, $rendered->count('recordlist-filter-editor'));
                    self::assertSame(0, $rendered->count('recordlist-filter-triggers'));
                    self::assertNull($rendered->text('[data-records-list-types-notice="saved-filters"]'));
                    self::assertNull($rendered->text('[data-records-list-types-notice="workspace"]'));
                }
            }
        }

        // 2. In WORKSPACE (1), WS2's version is rejected while WS1's own version resolves to canonical STORAGE.
        $this->logIn(self::EDITOR);
        $this->switchWorkspace(self::WORKSPACE);
        $this->saveExternalFilter('tt_content', 'header', 'contains', 'Alpha', overview: true);

        $callsBefore = $passThrough->calls;
        self::assertSame(
            403,
            $middleware->process($this->createRouteRequest('recordlist_filter_sheet', 'GET', ['id' => $ws2VersionUid]), $passThrough)->getStatusCode(),
        );
        self::assertSame($callsBefore, $passThrough->calls);
        $assertApplyGateApplies($ws2VersionUid, false);

        $ws2List = $this->renderList($ws2VersionUid, ['table' => 'tt_content', 'displayMode' => 'list']);
        self::assertSame(0, $ws2List->count('recordlist-filter-editor'));
        self::assertNull($ws2List->text('[data-records-list-types-notice="workspace"]'));

        $ws1Response = $middleware->process($this->createRouteRequest('recordlist_filter_sheet', 'GET', ['id' => $ws1VersionUid]), $passThrough);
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

    #[Test]
    public function inaccessiblePagesAndMismatchedBodyPageIdsNeverExposeRecordlistFilter(): void
    {
        $this->setPageTsConfig(self::STORAGE, 'mod.web_list.filters.provider = native');
        $this->setPageTsConfig(self::SECOND_STORAGE, 'mod.web_list.filters.provider = recordlist_filter');
        $this->setPageTsConfig(self::RESTRICTED_STORAGE, 'mod.web_list.filters.provider = recordlist_filter');
        $this->setUserTsConfig(self::EDITOR, 'page.mod.web_list.filters.provider = recordlist_filter');
        $this->add('tt_content', 'storageItem', ['header' => 'Storage item'], self::STORAGE);
        $this->add('tt_content', 'secret', ['header' => 'Restricted content'], self::RESTRICTED_STORAGE);

        $this->logIn(self::EDITOR);
        $this->saveExternalFilter('tt_content', 'header', 'contains', 'Restricted', overview: true);

        // Non-admin on root page 0 and restricted page across all views.
        foreach (['list', 'grid', 'compact', 'teaser'] as $viewMode) {
            $rootSingle = $this->renderList(0, ['table' => 'tt_content', 'displayMode' => $viewMode]);
            self::assertSame(0, $rootSingle->count('recordlist-filter-editor'));
            self::assertSame(0, $rootSingle->count('recordlist-filter-triggers'));
            self::assertNull($rootSingle->text('[data-records-list-types-notice="saved-filters"]'));

            $restrictedSingle = $this->renderList(self::RESTRICTED_STORAGE, ['table' => 'tt_content', 'displayMode' => $viewMode]);
            self::assertSame(0, $restrictedSingle->count('recordlist-filter-editor'));
            self::assertSame(0, $restrictedSingle->count('recordlist-filter-triggers'));

            $restrictedAll = $this->renderList(self::RESTRICTED_STORAGE, ['displayMode' => $viewMode]);
            self::assertSame(0, $restrictedAll->count('recordlist-filter-editor'));
            self::assertSame(0, $restrictedAll->count('recordlist-filter-triggers'));
            self::assertNull($restrictedAll->text('[data-records-list-types-notice="saved-filters"]'));
        }

        // POST body page id cannot bypass inaccessible PageContext or override native provider.
        $this->setUserTsConfig(self::EDITOR, '');
        $this->logIn(self::EDITOR);
        $inaccessibleList = $this->renderList(self::RESTRICTED_STORAGE, ['table' => 'tt_content', 'displayMode' => 'list'], ['id' => self::SECOND_STORAGE]);
        self::assertSame(0, $inaccessibleList->count('recordlist-filter-editor'));
        self::assertSame(0, $inaccessibleList->count('recordlist-filter-triggers'));

        $nativeList = $this->renderList(self::STORAGE, ['table' => 'tt_content', 'displayMode' => 'list'], ['id' => self::SECOND_STORAGE]);
        self::assertSame(0, $nativeList->count('recordlist-filter-editor'));
        self::assertSame(0, $nativeList->count('recordlist-filter-triggers'));
    }

    #[Test]
    public function queryAdminModuleMenuVisibilityAndEditorRootSearchWork(): void
    {
        // Query records admin module is hidden by default and can be restored via User TSconfig.
        $moduleProvider = $this->get(ModuleProvider::class);
        self::assertTrue($moduleProvider->isModuleRegistered('system_database_recordlist_query'));

        $defaultMenuIdentifiers = $this->collectMenuModuleIdentifiers($moduleProvider->getModulesForModuleMenu($this->backendUser()));
        self::assertNotContains('system_database_recordlist_query', $defaultMenuIdentifiers);

        $this->setUserTsConfig(self::ADMIN, 'options.hideModules := removeFromList(system_database_recordlist_query)');
        $this->logIn(self::ADMIN);
        $restoredMenuIdentifiers = $this->collectMenuModuleIdentifiers($moduleProvider->getModulesForModuleMenu($this->backendUser()));
        self::assertContains('system_database_recordlist_query', $restoredMenuIdentifiers);

        // Editor root search applies saved recordlist_filter rules.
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
