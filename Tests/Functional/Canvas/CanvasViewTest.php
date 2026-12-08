<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Tests\Functional\Canvas;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\DateTimeAspect;
use Webconsulting\RecordsListTypes\Service\ViewModeResolver;
use Webconsulting\RecordsListTypes\Service\ViewTypeRegistry;
use Webconsulting\RecordsListTypes\Tests\Functional\Filter\AbstractRecordFilterTestCase;
use Webconsulting\RecordsListTypes\Tests\Functional\Filter\RenderedRecordList;

/**
 * Functional tests for the Canvas view backend and ModifyRecordViewVariablesEvent.
 */
final class CanvasViewTest extends AbstractRecordFilterTestCase
{
    private const string CANVAS_FIXTURE_TSCONFIG = <<<'TS'
mod.web_list.viewMode.allowed := addToList(canvas)
mod.web_list.viewMode.types.canvas.templateRootPath = EXT:test_canvas_fixture/Resources/Private/Templates/
TS;

    protected array $testExtensionsToLoad = [
        'webconsulting/records-list-types',
        __DIR__ . '/../Filter/Fixtures/Extensions/test_filter_fixture',
        __DIR__ . '/../Fixtures/Extensions/test_canvas_fixture',
    ];

    protected function setPageTsConfig(int $pageId, string $tsConfig): void
    {
        parent::setPageTsConfig($pageId, $tsConfig);
        $this->get(ViewTypeRegistry::class)->clearCache();
    }

    #[Test]
    public function canvasAvailabilityEmptyPageTableOrderRelationsModeAndWorkspaceConfigWork(): void
    {
        // 1. Disallowed by default: not offered, not rendered, even with stored preference.
        $this->setPageTsConfig(
            self::STORAGE,
            'mod.web_list.viewMode.types.canvas.templateRootPath = EXT:test_canvas_fixture/Resources/Private/Templates/',
        );
        $this->add('tt_content', 'content', ['header' => 'Canvas Content', 'CType' => 'text']);

        $resolver = $this->get(ViewModeResolver::class);
        self::assertFalse($resolver->isModeAllowed('canvas', self::STORAGE));
        self::assertFalse($resolver->getViewModesForDisplay(self::STORAGE)['canvas']['allowed']);

        $disallowed = $this->renderList(self::STORAGE, ['displayMode' => 'canvas']);
        $disallowedDoc = $this->parseHtml($disallowed->html);
        self::assertNull($disallowedDoc->querySelector('#canvas-fixture-root'));
        self::assertNotSame([], $disallowed->uids('tt_content'));
        self::assertNull($disallowedDoc->querySelector('.module-docheader a[href*="displayMode=canvas"]'));
        self::assertNotNull($disallowedDoc->querySelector('.module-docheader a[href*="displayMode=grid"]'));

        $resolver->setUserPreference('canvas', self::STORAGE);
        $fromPref = $this->renderList(self::STORAGE);
        self::assertNull($this->parseHtml($fromPref->html)->querySelector('#canvas-fixture-root'));
        self::assertNotSame([], $fromPref->uids('tt_content'));
        unset($this->backendUser()->uc['records_view_mode']);

        // 2. Empty page yields empty zones with valid config and listViewUrl.
        $this->setPageTsConfig(self::SECOND_STORAGE, self::CANVAS_FIXTURE_TSCONFIG);
        $emptyPayload = $this->extractCanvasPayload($this->renderList(self::SECOND_STORAGE, ['displayMode' => 'canvas'])->html);
        $emptyConfig = $this->asAssoc($emptyPayload['config'] ?? null);
        self::assertSame(self::SECOND_STORAGE, $emptyConfig['pageId']);
        self::assertSame('*', $emptyConfig['scope']);
        self::assertFalse($emptyConfig['isSingleTable']);
        self::assertSame([], $emptyPayload['zones']);
        self::assertSame([], $emptyPayload['notices']);
        $emptyListQuery = RenderedRecordList::queryOf($this->asString($emptyPayload['listViewUrl'] ?? null));
        self::assertSame((string)self::SECOND_STORAGE, (string)($emptyListQuery['id'] ?? ''));
        self::assertSame('list', $emptyListQuery['displayMode'] ?? null);

        // 3. Enabled on populated page: zones match List table order + config metadata + LIVE/WS state.
        $this->setPageTsConfig(self::STORAGE, self::CANVAS_FIXTURE_TSCONFIG);
        $this->add('sys_category', 'category', ['title' => 'Canvas Category']);
        $this->add('fe_users', 'user', ['username' => 'canvas_user', 'name' => 'Canvas User']);

        $listTables = $this->renderedTableOrder($this->renderList(self::STORAGE, ['displayMode' => 'list'])->html);
        self::assertContains('pages', $listTables);
        self::assertContains('tt_content', $listTables);
        self::assertContains('sys_category', $listTables);
        self::assertContains('fe_users', $listTables);

        $canvasRendered = $this->renderList(self::STORAGE, ['displayMode' => 'canvas']);
        self::assertNotNull($this->parseHtml($canvasRendered->html)->querySelector('.module-docheader a[href*="displayMode=canvas"]'));
        $payload = $this->extractCanvasPayload($canvasRendered->html);
        $rawConfigJson = $this->extractRawScriptContent($canvasRendered->html, '#canvas-config');
        $configObject = json_decode($rawConfigJson, false, 512, JSON_THROW_ON_ERROR);
        self::assertInstanceOf(\stdClass::class, $configObject);
        self::assertStringContainsString('"positions":{}', $rawConfigJson);
        self::assertInstanceOf(\stdClass::class, $configObject->positions);
        self::assertSame([], $configObject->links);

        $config = $this->asAssoc($payload['config'] ?? null);
        self::assertSame(self::STORAGE, $config['pageId']);
        self::assertSame('*', $config['scope']);
        self::assertFalse($config['isSingleTable']);
        self::assertTrue($config['canArrange']);
        self::assertFalse($config['hasSavedLayout']);
        self::assertStringContainsString('/records-list-types/canvas-layout/save', $this->asString($config['saveUrl'] ?? null));
        self::assertStringContainsString('token=', $this->asString($config['saveUrl'] ?? null));
        self::assertStringContainsString('/records-list-types/canvas-layout/reset', $this->asString($config['resetUrl'] ?? null));
        self::assertStringContainsString('token=', $this->asString($config['resetUrl'] ?? null));
        self::assertSame('selected', $config['relationsMode']);
        self::assertSame(self::ADMIN, $config['userId']);
        self::assertFalse($config['inWorkspace']);
        self::assertIsArray($config['versionedTables'] ?? null);
        self::assertContains('tt_content', $config['versionedTables']);
        self::assertSame([], $payload['notices']);

        $listViewQuery = RenderedRecordList::queryOf($this->asString($payload['listViewUrl'] ?? null));
        self::assertSame((string)self::STORAGE, (string)($listViewQuery['id'] ?? ''));
        self::assertSame('list', $listViewQuery['displayMode'] ?? null);
        self::assertArrayNotHasKey('table', $listViewQuery);
        self::assertArrayNotHasKey('searchTerm', $listViewQuery);

        $canvasTables = array_map(
            fn(array $zone): string => $this->asString($zone['tableName'] ?? null),
            $this->asList($payload['zones'] ?? null),
        );
        self::assertSame($listTables, $canvasTables);

        // tableDisplayOrder moves List and Canvas identically.
        $this->setPageTsConfig(
            self::STORAGE,
            self::CANVAS_FIXTURE_TSCONFIG . "\nmod.web_list.tableDisplayOrder.fe_users.before = pages",
        );
        $reorderedListTables = $this->renderedTableOrder($this->renderList(self::STORAGE, ['displayMode' => 'list'])->html);
        $reorderedCanvasTables = array_map(
            fn(array $zone): string => $this->asString($zone['tableName'] ?? null),
            $this->asList($this->extractCanvasPayload($this->renderList(self::STORAGE, ['displayMode' => 'canvas'])->html)['zones'] ?? null),
        );
        self::assertSame('fe_users', $reorderedListTables[0] ?? null);
        self::assertSame($reorderedListTables, $reorderedCanvasTables);

        // 4. relationsMode reads TSconfig with fallback to selected.
        foreach (['off' => 'off', 'all' => 'all', 'invalid_value' => 'selected'] as $configured => $expected) {
            $this->setPageTsConfig(self::SECOND_STORAGE, self::CANVAS_FIXTURE_TSCONFIG . "\nmod.web_list.canvasView.relations = " . $configured);
            $relConfig = $this->asAssoc($this->extractCanvasPayload($this->renderList(self::SECOND_STORAGE, ['displayMode' => 'canvas'])->html)['config'] ?? null);
            self::assertSame($expected, $relConfig['relationsMode']);
        }

        // 5. Workspace config exposes inWorkspace = true.
        $this->switchWorkspace(self::WORKSPACE);
        $wsConfig = $this->asAssoc($this->extractCanvasPayload($this->renderList(self::STORAGE, ['displayMode' => 'canvas'])->html)['config'] ?? null);
        self::assertSame(self::ADMIN, $wsConfig['userId']);
        self::assertTrue($wsConfig['inWorkspace']);
        self::assertIsArray($wsConfig['versionedTables'] ?? null);
        self::assertContains('tt_content', $wsConfig['versionedTables']);
    }

    #[Test]
    public function perTypeItemsLimitSingleTablePaginationFilterUrlAndDisableSingleTableViewWork(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->add('tt_content', 'm' . $i, ['header' => 'CanvasMatch ' . $i, 'CType' => 'text', 'hidden' => 0], self::SECOND_STORAGE);
        }
        $this->add('tt_content', 'other', ['header' => 'Unrelated Element', 'CType' => 'text', 'hidden' => 1], self::SECOND_STORAGE);
        $this->add('sys_category', 'cat1', ['title' => 'Cat 1'], self::SECOND_STORAGE);
        $this->add('sys_category', 'cat2', ['title' => 'Cat 2'], self::SECOND_STORAGE);

        // 1. Per-type itemsLimitPerTable controls truncation in Canvas (2) and Grid (3) vs global (4), plus filterUrl.
        $this->setPageTsConfig(
            self::SECOND_STORAGE,
            self::CANVAS_FIXTURE_TSCONFIG . "\n"
            . "mod.web_list.viewMode.itemsLimitPerTable = 4\n"
            . "mod.web_list.viewMode.types.canvas.itemsLimitPerTable = 2\n"
            . "mod.web_list.viewMode.types.canvas.itemsPerPage = 2\n"
            . "mod.web_list.viewMode.types.grid.itemsLimitPerTable = 3\n"
            . 'mod.web_list.filters.table.sys_category.enabled = 0',
        );

        $canvasPayload = $this->extractCanvasPayload($this->renderList(self::SECOND_STORAGE, ['displayMode' => 'canvas'])->html);
        $zonesByTable = $this->zonesByTable($canvasPayload);

        $contentZone = $zonesByTable['tt_content'];
        self::assertSame(2, $contentZone['shownCount']);
        self::assertSame(6, $contentZone['totalCount']);
        self::assertTrue($contentZone['hasMore']);
        self::assertSame(4, $contentZone['moreCount']);
        $moreQuery = RenderedRecordList::queryOf($this->asString($contentZone['moreUrl'] ?? null));
        self::assertSame((string)self::SECOND_STORAGE, (string)($moreQuery['id'] ?? ''));
        self::assertSame('tt_content', $moreQuery['table'] ?? null);
        self::assertSame('canvas', $moreQuery['displayMode'] ?? null);

        $filterQuery = RenderedRecordList::queryOf($this->asString($contentZone['filterUrl'] ?? null));
        self::assertSame((string)self::SECOND_STORAGE, (string)($filterQuery['id'] ?? ''));
        self::assertSame('tt_content', $filterQuery['table'] ?? null);
        self::assertSame('canvas', $filterQuery['displayMode'] ?? null);
        self::assertSame('1', $filterQuery['filters'] ?? null);
        self::assertSame(0, $this->asAssoc($contentZone['filters'] ?? null)['activeCount']);

        $categoryZone = $zonesByTable['sys_category'];
        self::assertSame(2, $categoryZone['shownCount']);
        self::assertSame(2, $categoryZone['totalCount']);
        self::assertFalse($categoryZone['hasMore']);
        self::assertSame(0, $categoryZone['moreCount']);
        self::assertSame('', $categoryZone['moreUrl']);
        self::assertSame('', $categoryZone['filterUrl']);
        self::assertSame(0, $this->asAssoc($categoryZone['filters'] ?? null)['activeCount']);

        self::assertCount(3, $this->renderList(self::SECOND_STORAGE, ['displayMode' => 'grid'])->uids('tt_content'));

        // 2. Single-table mode sets scope, pagination, searchTerm in listViewUrl, and active filter count.
        $singleRendered = $this->renderList(self::SECOND_STORAGE, [
            'displayMode' => 'canvas',
            'table' => 'tt_content',
            'searchTerm' => 'CanvasMatch',
        ]);
        $singlePayload = $this->extractCanvasPayload($singleRendered->html);
        $singleConfig = $this->asAssoc($singlePayload['config'] ?? null);
        self::assertSame(self::SECOND_STORAGE, $singleConfig['pageId']);
        self::assertSame('tt_content', $singleConfig['scope']);
        self::assertTrue($singleConfig['isSingleTable']);

        $listViewQuery = RenderedRecordList::queryOf($this->asString($singlePayload['listViewUrl'] ?? null));
        self::assertSame('list', $listViewQuery['displayMode'] ?? null);
        self::assertSame('tt_content', $listViewQuery['table'] ?? null);
        self::assertSame('CanvasMatch', $listViewQuery['searchTerm'] ?? null);

        $singleZone = $this->asList($singlePayload['zones'] ?? null)[0];
        self::assertSame(2, $singleZone['shownCount']);
        self::assertSame(5, $singleZone['totalCount']);
        self::assertFalse($singleZone['hasMore']);
        self::assertSame(3, $singleZone['moreCount']);
        self::assertSame('', $singleZone['moreUrl']);

        $probe = $this->parseHtml($singleRendered->html)->querySelector('.canvas-zone-probe[data-table="tt_content"]');
        self::assertNotNull($probe);
        self::assertSame('1', $probe->getAttribute('data-current-page'));
        self::assertSame('3', $probe->getAttribute('data-number-of-pages'));
        self::assertSame('1', $probe->getAttribute('data-has-pagination'));
        $paginationQuery = RenderedRecordList::queryOf((string)$probe->getAttribute('data-pagination-url'));
        self::assertSame('tt_content', $paginationQuery['table'] ?? null);
        self::assertSame('canvas', $paginationQuery['displayMode'] ?? null);

        $filteredPayload = $this->extractCanvasPayload($this->renderList(self::SECOND_STORAGE, [
            'displayMode' => 'canvas',
            'table' => 'tt_content',
            'filters' => '1',
            'recordFilters' => [
                'tt_content' => ['title' => 'CanvasMatch 1', 'hidden' => '0', 'unknownFilter' => 'ignored'],
            ],
        ])->html);
        $filteredZone = $this->zonesByTable($filteredPayload)['tt_content'];
        self::assertSame(1, $filteredZone['shownCount']);
        self::assertSame(2, $this->asAssoc($filteredZone['filters'] ?? null)['activeCount']);
        self::assertNotSame('', $filteredZone['filterUrl']);

        // 3. disableSingleTableView clears moreUrl, filterUrl and heading link.
        $this->setPageTsConfig(
            self::SECOND_STORAGE,
            self::CANVAS_FIXTURE_TSCONFIG . "\nmod.web_list.disableSingleTableView = 1\nmod.web_list.viewMode.types.canvas.itemsLimitPerTable = 1",
        );
        $disabledSingle = $this->renderList(self::SECOND_STORAGE, ['displayMode' => 'canvas']);
        $disabledZone = $this->zonesByTable($this->extractCanvasPayload($disabledSingle->html))['tt_content'];
        self::assertTrue($disabledZone['hasMore']);
        self::assertSame(5, $disabledZone['moreCount']);
        self::assertSame('', $disabledZone['moreUrl']);
        self::assertSame('', $disabledZone['filterUrl']);
        self::assertSame(
            '',
            $this->parseHtml($disabledSingle->html)->querySelector('.canvas-zone-probe[data-table="tt_content"]')?->getAttribute('data-heading-link-url'),
        );
    }

    #[Test]
    public function recordStatesStateSummarySearchTextAndWorkspaceVersionsWork(): void
    {
        $fixedNow = 1_780_000_000;
        $this->get(Context::class)->setAspect('date', new DateTimeAspect(new \DateTimeImmutable('@' . $fixedNow)));
        $this->setPageTsConfig(self::SECOND_STORAGE, self::CANVAS_FIXTURE_TSCONFIG);
        $this->setPageTsConfig(self::SUB_STORAGE, self::CANVAS_FIXTURE_TSCONFIG);

        // 1. Visibility states, stateWhenShown, stateSummary and stripped searchText on SECOND_STORAGE.
        $visibleUid = $this->add('tt_content', 'visible', [
            'header' => 'Visible Alpha', 'bodytext' => '<p>Hello <strong>Canvas</strong></p>', 'CType' => 'text', 'hidden' => 0, 'starttime' => 0, 'endtime' => 0,
        ], self::SECOND_STORAGE);
        $hiddenUid = $this->add('tt_content', 'hidden', ['header' => 'Hidden Plain', 'CType' => 'text', 'hidden' => 1], self::SECOND_STORAGE);
        $scheduledUid = $this->add('tt_content', 'scheduled', ['header' => 'Scheduled Record', 'CType' => 'text', 'hidden' => 0, 'starttime' => $fixedNow + 3600], self::SECOND_STORAGE);
        $expiredUid = $this->add('tt_content', 'expired', ['header' => 'Expired Record', 'CType' => 'text', 'hidden' => 0, 'endtime' => $fixedNow - 3600], self::SECOND_STORAGE);
        $hiddenScheduledUid = $this->add('tt_content', 'hiddenScheduled', ['header' => 'Hidden Scheduled', 'CType' => 'text', 'hidden' => 1, 'starttime' => $fixedNow + 7200], self::SECOND_STORAGE);
        $hiddenExpiredUid = $this->add('tt_content', 'hiddenExpired', ['header' => 'Hidden Expired', 'CType' => 'text', 'hidden' => 1, 'endtime' => $fixedNow - 7200], self::SECOND_STORAGE);

        $stateZone = $this->zonesByTable($this->extractCanvasPayload($this->renderList(self::SECOND_STORAGE, ['displayMode' => 'canvas'])->html))['tt_content'];
        $stateRecords = $this->recordsByCardId($stateZone);
        self::assertSame(['visible' => 1, 'hidden' => 3, 'scheduled' => 1, 'expired' => 1, 'workspace' => 0], $stateZone['stateSummary']);

        $visible = $stateRecords['tt_content:' . $visibleUid];
        self::assertSame('visible', $visible['state']);
        self::assertSame('visible', $visible['stateWhenShown']);
        self::assertSame(0, $visible['relationCount']);
        self::assertSame([], $visible['related']);
        $searchText = $this->asString($visible['searchText'] ?? null);
        self::assertStringContainsString('visible alpha', $searchText);
        self::assertStringContainsString('hello canvas', $searchText);
        self::assertStringContainsString((string)$visibleUid, $searchText);
        self::assertStringNotContainsString('<strong>', $searchText);

        self::assertSame(['hidden', 'visible'], [$stateRecords['tt_content:' . $hiddenUid]['state'], $stateRecords['tt_content:' . $hiddenUid]['stateWhenShown']]);
        self::assertSame(['scheduled', 'scheduled'], [$stateRecords['tt_content:' . $scheduledUid]['state'], $stateRecords['tt_content:' . $scheduledUid]['stateWhenShown']]);
        self::assertSame(['expired', 'expired'], [$stateRecords['tt_content:' . $expiredUid]['state'], $stateRecords['tt_content:' . $expiredUid]['stateWhenShown']]);
        self::assertSame(['hidden', 'scheduled'], [$stateRecords['tt_content:' . $hiddenScheduledUid]['state'], $stateRecords['tt_content:' . $hiddenScheduledUid]['stateWhenShown']]);
        self::assertSame(['hidden', 'expired'], [$stateRecords['tt_content:' . $hiddenExpiredUid]['state'], $stateRecords['tt_content:' . $hiddenExpiredUid]['stateWhenShown']]);

        // 2. Workspace versions, moves and new records on SUB_STORAGE produce stable cardIds & workspace summary.
        $liveUnchangedUid = $this->add('tt_content', 'unchanged', ['header' => 'Live Unchanged', 'CType' => 'text'], self::SUB_STORAGE);
        $liveModifiedUid = $this->add('tt_content', 'modified', ['header' => 'Live Before Change', 'CType' => 'text'], self::SUB_STORAGE);
        $liveMovedUid = $this->add('tt_content', 'moved', ['header' => 'Live Moved Here', 'CType' => 'text'], self::STORAGE);

        $this->switchWorkspace(self::WORKSPACE);
        $this->modifyRecord('tt_content', $liveModifiedUid, ['header' => 'Changed In Workspace']);
        $this->moveRecord('tt_content', $liveMovedUid, self::SUB_STORAGE);
        $workspaceNewUid = $this->add('tt_content', 'wsNew', ['header' => 'New In Workspace', 'CType' => 'text'], self::SUB_STORAGE);

        $wsZone = $this->zonesByTable($this->extractCanvasPayload($this->renderList(self::SUB_STORAGE, ['displayMode' => 'canvas'])->html))['tt_content'];
        $wsRecords = $this->recordsByCardId($wsZone);
        self::assertCount(4, $wsRecords);
        self::assertNull($wsRecords['tt_content:' . $liveUnchangedUid]['workspaceState']);
        self::assertSame('changed', $wsRecords['tt_content:' . $liveModifiedUid]['workspaceState']);
        self::assertSame('Changed In Workspace', $wsRecords['tt_content:' . $liveModifiedUid]['title']);
        self::assertSame('move', $wsRecords['tt_content:' . $liveMovedUid]['workspaceState']);
        self::assertSame('new', $wsRecords['tt_content:' . $workspaceNewUid]['workspaceState']);
        self::assertSame(['visible' => 4, 'hidden' => 0, 'scheduled' => 0, 'expired' => 0, 'workspace' => 3], $wsZone['stateSummary']);
    }

    #[Test]
    public function canvasCardsAndSearchTextRespectExcludePermissionsWhilePreservingVisibilityStates(): void
    {
        $fixedNow = 1_780_000_000;
        $this->get(Context::class)->setAspect('date', new DateTimeAspect(new \DateTimeImmutable('@' . $fixedNow)));
        $this->setPageTsConfig(self::SECOND_STORAGE, self::CANVAS_FIXTURE_TSCONFIG);

        $secretPageUid = $this->add('pages', 'secretCanvasPage', [
            'title' => 'Visible Canvas Page', 'abstract' => 'Confidential Canvas Abstract', 'doktype' => 1, 'perms_everybody' => 31,
        ], self::SECOND_STORAGE);
        $hiddenUid = $this->add('tt_content', 'editorHidden', [
            'header' => 'Hidden For Editor', 'subheader' => 'Secret Subheader', 'CType' => 'text', 'hidden' => 1, 'starttime' => $fixedNow + 3600,
        ], self::SECOND_STORAGE);
        $scheduledUid = $this->add('tt_content', 'editorScheduled', [
            'header' => 'Scheduled For Editor', 'CType' => 'text', 'hidden' => 0, 'starttime' => $fixedNow + 3600,
        ], self::SECOND_STORAGE);
        $expiredUid = $this->add('tt_content', 'editorExpired', [
            'header' => 'Expired For Editor', 'CType' => 'text', 'hidden' => 0, 'endtime' => $fixedNow - 3600,
        ], self::SECOND_STORAGE);

        $editor = $this->logIn(self::EDITOR);
        $editor->groupData['tables_select'] = 'pages,tt_content';
        $editor->groupData['non_exclude_fields'] = '';

        $restrictedPayload = $this->extractCanvasPayload($this->renderList(self::SECOND_STORAGE, ['displayMode' => 'canvas'])->html);
        $restrictedPage = $this->recordsByCardId($this->zonesByTable($restrictedPayload)['pages'])['pages:' . $secretPageUid];
        self::assertSame('Visible Canvas Page', $restrictedPage['title']);
        self::assertStringNotContainsString('confidential canvas abstract', strtolower($this->asString($restrictedPage['searchText'] ?? null)));
        self::assertArrayNotHasKey('abstract', $this->asAssoc($restrictedPage['displayValues'] ?? null));
        self::assertArrayNotHasKey('abstract', $this->asAssoc($restrictedPage['rawRecord'] ?? null));

        // Visibility states remain accurate even when enablecolumns are stripped from rawRecord.
        $contentRecords = $this->recordsByCardId($this->zonesByTable($restrictedPayload)['tt_content']);
        self::assertSame('hidden', $contentRecords['tt_content:' . $hiddenUid]['state']);
        self::assertSame('scheduled', $contentRecords['tt_content:' . $hiddenUid]['stateWhenShown']);
        self::assertSame('scheduled', $contentRecords['tt_content:' . $scheduledUid]['state']);
        self::assertSame('expired', $contentRecords['tt_content:' . $expiredUid]['state']);
        foreach ($contentRecords as $record) {
            $raw = $this->asAssoc($record['rawRecord'] ?? null);
            self::assertArrayNotHasKey('hidden', $raw);
            self::assertArrayNotHasKey('starttime', $raw);
            self::assertArrayNotHasKey('endtime', $raw);
            self::assertArrayNotHasKey('subheader', $raw);
        }

        // Granting pages:abstract exposes it in searchText and displayValues.
        $editor->groupData['non_exclude_fields'] = 'pages:abstract';
        $grantedPayload = $this->extractCanvasPayload($this->renderList(self::SECOND_STORAGE, ['displayMode' => 'canvas'])->html);
        $grantedPage = $this->recordsByCardId($this->zonesByTable($grantedPayload)['pages'])['pages:' . $secretPageUid];
        self::assertStringContainsString('confidential canvas abstract', strtolower($this->asString($grantedPage['searchText'] ?? null)));
        self::assertArrayHasKey('abstract', $this->asAssoc($grantedPage['displayValues'] ?? null));
    }

    #[Test]
    public function listViewUrlPreservesFiltersSortingPagingAndTranslatesPageSizeWhileDocHeaderStripsArrays(): void
    {
        $this->setPageTsConfig(self::SECOND_STORAGE, self::CANVAS_FIXTURE_TSCONFIG . "\n" . <<<'TS'
mod.web_list.itemsLimitSingleTable = 2
mod.web_list.viewMode.types.canvas.itemsPerPage = 2
TS);
        $uidA = $this->add('tt_content', 'alphaA', ['header' => 'Alpha A', 'CType' => 'text', 'hidden' => 0], self::SECOND_STORAGE);
        $uidB = $this->add('tt_content', 'alphaB', ['header' => 'Alpha B', 'CType' => 'text', 'hidden' => 0], self::SECOND_STORAGE);
        $uidC = $this->add('tt_content', 'alphaC', ['header' => 'Alpha C', 'CType' => 'text', 'hidden' => 0], self::SECOND_STORAGE);
        $uidD = $this->add('tt_content', 'alphaD', ['header' => 'Alpha D', 'CType' => 'text', 'hidden' => 0], self::SECOND_STORAGE);
        $this->add('tt_content', 'alphaHidden', ['header' => 'Alpha Z', 'CType' => 'text', 'hidden' => 1], self::SECOND_STORAGE);
        $this->add('tt_content', 'betaVisible', ['header' => 'Beta', 'CType' => 'text', 'hidden' => 0], self::SECOND_STORAGE);

        // 1. Descending sort on page 2 -> [Alpha B, Alpha A], listViewUrl reproduces exact list.
        $renderedDesc = $this->renderList(self::SECOND_STORAGE, [
            'displayMode' => 'canvas', 'table' => 'tt_content', 'searchTerm' => 'Alpha', 'search_levels' => '2',
            'filters' => '1', 'pointer' => ['tt_content' => '2'], 'recordFilters' => ['tt_content' => ['hidden' => '0']],
            'sort' => ['tt_content' => ['field' => 'header', 'direction' => 'desc']], 'sortingMode' => ['tt_content' => 'field'],
        ]);
        $payloadDesc = $this->extractCanvasPayload($renderedDesc->html);
        $canvasDescUids = array_map(
            static fn(array $r): int => is_numeric($r['uid'] ?? null) ? (int)$r['uid'] : 0,
            $this->asList($this->zonesByTable($payloadDesc)['tt_content']['records'] ?? null),
        );
        self::assertSame([$uidB, $uidA], $canvasDescUids);

        $queryDesc = RenderedRecordList::queryOf($this->asString($payloadDesc['listViewUrl'] ?? null));
        self::assertSame((string)self::SECOND_STORAGE, (string)($queryDesc['id'] ?? ''));
        self::assertSame('list', $queryDesc['displayMode'] ?? null);
        self::assertSame('tt_content', $queryDesc['table'] ?? null);
        self::assertSame('Alpha', $queryDesc['searchTerm'] ?? null);
        self::assertSame('2', $queryDesc['search_levels'] ?? null);
        self::assertSame('1', $queryDesc['filters'] ?? null);
        self::assertSame(['tt_content' => ['hidden' => '0']], $queryDesc['recordFilters'] ?? null);
        self::assertSame('2', $queryDesc['pointer'] ?? null);
        self::assertSame('header', $queryDesc['sortField'] ?? null);
        self::assertSame('1', $queryDesc['sortRev'] ?? null);
        self::assertArrayNotHasKey('sort', $queryDesc);
        self::assertArrayNotHasKey('sortingMode', $queryDesc);
        $followedDesc = $queryDesc;
        unset($followedDesc['id']);
        self::assertSame([$uidB, $uidA], $this->renderList(self::SECOND_STORAGE, $followedDesc)->uids('tt_content'));

        // 2. Ascending sort on page 2 -> [Alpha C, Alpha D].
        $renderedAsc = $this->renderList(self::SECOND_STORAGE, [
            'displayMode' => 'canvas', 'table' => 'tt_content', 'searchTerm' => 'Alpha', 'search_levels' => '2',
            'filters' => '1', 'pointer' => ['tt_content' => '2'], 'recordFilters' => ['tt_content' => ['hidden' => '0']],
            'sort' => ['tt_content' => ['field' => 'header', 'direction' => 'asc']], 'sortingMode' => ['tt_content' => 'field'],
        ]);
        $queryAsc = RenderedRecordList::queryOf($this->asString($this->extractCanvasPayload($renderedAsc->html)['listViewUrl'] ?? null));
        self::assertSame('0', $queryAsc['sortRev'] ?? null);
        $followedAsc = $queryAsc;
        unset($followedAsc['id']);
        self::assertSame([$uidC, $uidD], $this->renderList(self::SECOND_STORAGE, $followedAsc)->uids('tt_content'));

        // 3. Manual sorting asc omits sortField/sortRev; manual desc passes sortField=sorting&sortRev=1.
        $queryManual = RenderedRecordList::queryOf($this->asString($this->extractCanvasPayload($this->renderList(self::SECOND_STORAGE, [
            'displayMode' => 'canvas', 'table' => 'tt_content', 'sortingMode' => ['tt_content' => 'manual'],
        ])->html)['listViewUrl'] ?? null));
        self::assertArrayNotHasKey('sortField', $queryManual);
        self::assertArrayNotHasKey('sortRev', $queryManual);

        $payloadManualDesc = $this->extractCanvasPayload($this->renderList(self::SECOND_STORAGE, [
            'displayMode' => 'canvas', 'table' => 'tt_content', 'sort' => ['tt_content' => ['direction' => 'desc']], 'sortingMode' => ['tt_content' => 'manual'],
        ])->html);
        $canvasOrder = array_map(
            static fn(array $card): int => is_numeric($card['uid'] ?? null) ? (int)$card['uid'] : 0,
            $this->asList($this->asList($payloadManualDesc['zones'] ?? null)[0]['records'] ?? null),
        );
        self::assertCount(2, $canvasOrder);
        $queryManualDesc = RenderedRecordList::queryOf($this->asString($payloadManualDesc['listViewUrl'] ?? null));
        self::assertSame('sorting', $queryManualDesc['sortField'] ?? null);
        self::assertSame('1', $queryManualDesc['sortRev'] ?? null);
        $followedManualDesc = $queryManualDesc;
        unset($followedManualDesc['id']);
        self::assertSame($canvasOrder, $this->renderList(self::SECOND_STORAGE, $followedManualDesc)->uids('tt_content'));

        // 4. Different page sizes: Canvas page 3 (size 2) -> List page 2 (size 4), and DocHeader strips arrays.
        $this->setPageTsConfig(
            self::SECOND_STORAGE,
            self::CANVAS_FIXTURE_TSCONFIG . "\nmod.web_list.viewMode.types.canvas.itemsPerPage = 2\nmod.web_list.itemsLimitSingleTable = 4",
        );
        $translatedRendered = $this->renderList(self::SECOND_STORAGE, [
            'displayMode' => 'canvas', 'table' => 'tt_content', 'pointer' => ['tt_content' => 3],
            'sort' => ['tt_content' => ['field' => 'header', 'direction' => 'desc']], 'sortingMode' => ['tt_content' => 'field'],
        ]);
        $translatedQuery = RenderedRecordList::queryOf($this->asString($this->extractCanvasPayload($translatedRendered->html)['listViewUrl'] ?? null));
        self::assertSame('2', (string)($translatedQuery['pointer'] ?? ''));

        $listModeLink = $this->parseHtml($translatedRendered->html)->querySelector('.module-docheader a[href*="displayMode=list"]');
        self::assertNotNull($listModeLink);
        $docHeaderQuery = RenderedRecordList::queryOf((string)$listModeLink->getAttribute('href'));
        self::assertSame('list', $docHeaderQuery['displayMode'] ?? null);
        self::assertSame('tt_content', $docHeaderQuery['table'] ?? null);
        self::assertArrayNotHasKey('pointer', $docHeaderQuery);
        self::assertArrayNotHasKey('sort', $docHeaderQuery);
        self::assertArrayNotHasKey('sortingMode', $docHeaderQuery);

        // 5. Unreadable exclude sort field for editor is dropped, not forwarded.
        $editor = $this->logIn(self::EDITOR);
        $editor->groupData['tables_select'] = 'pages,tt_content';
        $editor->groupData['non_exclude_fields'] = '';
        $queryForbidden = RenderedRecordList::queryOf($this->asString($this->extractCanvasPayload($this->renderList(self::SECOND_STORAGE, [
            'displayMode' => 'canvas', 'table' => 'tt_content',
            'sort' => ['tt_content' => ['field' => 'subheader', 'direction' => 'desc']], 'sortingMode' => ['tt_content' => 'field'],
        ])->html)['listViewUrl'] ?? null));
        self::assertArrayNotHasKey('sortField', $queryForbidden);
        self::assertArrayNotHasKey('sortRev', $queryForbidden);
        self::assertArrayNotHasKey('sort', $queryForbidden);
        self::assertArrayNotHasKey('sortingMode', $queryForbidden);
    }

    #[Test]
    public function pageTranslationsUseCoreRendererInCanvasMode(): void
    {
        $this->setPageTsConfig(self::SECOND_STORAGE, self::CANVAS_FIXTURE_TSCONFIG);
        $this->localizeRecord('pages', self::SECOND_STORAGE, self::GERMAN);
        $this->add('tt_content', 'item', ['header' => 'Translated Page Content', 'CType' => 'text'], self::SECOND_STORAGE);
        $this->backendUser()->pushModuleData('records', ['languages' => [0, self::GERMAN]]);

        $canvasDocument = $this->parseHtml($this->renderList(self::SECOND_STORAGE, ['displayMode' => 'canvas'])->html);
        self::assertSame(1, $canvasDocument->querySelectorAll('#canvas-fixture-root')->length);
        self::assertNull($canvasDocument->querySelector('.records-list-types-page-translations'));
        self::assertNotNull($canvasDocument->querySelector('tr.t3js-entity[data-table="pages"]'));

        $gridDocument = $this->parseHtml($this->renderList(self::SECOND_STORAGE, ['displayMode' => 'grid'])->html);
        self::assertNotNull($gridDocument->querySelector('.records-list-types-page-translations'));
    }

    #[Test]
    public function modifyRecordViewVariablesEventLetsListenersAddVariablesForOtherViewTypes(): void
    {
        $this->setPageTsConfig(
            self::SECOND_STORAGE,
            "mod.web_list.viewMode.types.grid.template = EventProbeView\n"
            . 'mod.web_list.viewMode.types.grid.templateRootPath = EXT:test_canvas_fixture/Resources/Private/Templates/',
        );
        $this->add('tt_content', 'item', ['header' => 'Event Probe Item', 'CType' => 'text'], self::SECOND_STORAGE);

        $probe = $this->parseHtml($this->renderList(self::SECOND_STORAGE, ['displayMode' => 'grid', 'table' => 'tt_content'])->html)
            ->querySelector('#event-probe-root');
        self::assertNotNull($probe);
        self::assertSame('grid', $probe->getAttribute('data-view-mode'));
        self::assertSame('probe:grid:' . self::SECOND_STORAGE . ':tt_content', $probe->getAttribute('data-probe-value'));
        self::assertSame('0', $probe->getAttribute('data-has-canvas'));
    }

    private function parseHtml(string $html): \Dom\HTMLDocument
    {
        return \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
    }

    /**
     * @return list<string>
     */
    private function renderedTableOrder(string $html): array
    {
        $tables = [];
        foreach ($this->parseHtml($html)->querySelectorAll('.recordlist[id^="t3-table-"]') as $element) {
            $tables[] = substr((string)$element->getAttribute('id'), strlen('t3-table-'));
        }

        return $tables;
    }

    /**
     * @return array<string, mixed>
     */
    private function extractCanvasPayload(string $html): array
    {
        return $this->asAssoc(json_decode($this->extractRawScriptContent($html, '#canvas-payload'), true, 512, JSON_THROW_ON_ERROR));
    }

    private function extractRawScriptContent(string $html, string $selector): string
    {
        $node = $this->parseHtml($html)->querySelector($selector);
        self::assertNotNull($node, 'Expected fixture element ' . $selector . ' in rendered HTML.');

        return trim((string)$node->textContent);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, array<string, mixed>>
     */
    private function zonesByTable(array $payload): array
    {
        $byTable = [];
        foreach ($this->asList($payload['zones'] ?? null) as $zone) {
            $byTable[$this->asString($zone['tableName'] ?? null)] = $zone;
        }

        return $byTable;
    }

    /**
     * @param array<string, mixed> $zone
     * @return array<string, array<string, mixed>>
     */
    private function recordsByCardId(array $zone): array
    {
        $byCardId = [];
        foreach ($this->asList($zone['records'] ?? null) as $record) {
            $byCardId[$this->asString($record['cardId'] ?? null)] = $record;
        }

        return $byCardId;
    }

    /**
     * @return array<string, mixed>
     */
    private function asAssoc(mixed $value): array
    {
        self::assertIsArray($value);
        $result = [];
        foreach ($value as $key => $item) {
            $result[(string)$key] = $item;
        }

        return $result;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function asList(mixed $value): array
    {
        self::assertIsArray($value);
        $result = [];
        foreach ($value as $item) {
            $result[] = $this->asAssoc($item);
        }

        return $result;
    }

    private function asString(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }
}
