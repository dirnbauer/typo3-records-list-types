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
 * Functional tests for the read-only Canvas view backend (milestone M3a) and
 * the ModifyRecordViewVariablesEvent extension point.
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
    public function canvasIsNotOfferedAndNotRenderedUnlessAllowed(): void
    {
        $this->setPageTsConfig(
            self::STORAGE,
            'mod.web_list.viewMode.types.canvas.templateRootPath = EXT:test_canvas_fixture/Resources/Private/Templates/',
        );
        $this->add('tt_content', 'alpha', ['header' => 'Alpha Content', 'CType' => 'text']);

        $resolver = $this->get(ViewModeResolver::class);
        self::assertFalse($resolver->isModeAllowed('canvas', self::STORAGE));
        self::assertFalse($resolver->getViewModesForDisplay(self::STORAGE)['canvas']['allowed']);

        $rendered = $this->renderList(self::STORAGE, ['displayMode' => 'canvas']);
        $document = $this->parseHtml($rendered->html);

        self::assertNull($document->querySelector('#canvas-fixture-root'));
        self::assertNotSame([], $rendered->uids('tt_content'));
        self::assertNull($document->querySelector('.module-docheader a[href*="displayMode=canvas"]'));
        self::assertNotNull($document->querySelector('.module-docheader a[href*="displayMode=grid"]'));

        // Even a stored user preference for canvas must fall back when canvas is disallowed.
        $resolver->setUserPreference('canvas', self::STORAGE);
        $renderedFromPreference = $this->renderList(self::STORAGE);
        $preferenceDocument = $this->parseHtml($renderedFromPreference->html);
        self::assertNull($preferenceDocument->querySelector('#canvas-fixture-root'));
        self::assertNull($preferenceDocument->querySelector('.module-docheader a[href*="displayMode=canvas"]'));
        self::assertNotSame([], $renderedFromPreference->uids('tt_content'));
    }

    #[Test]
    public function allTablesPageYieldsOneZonePerListTableInTheSameOrder(): void
    {
        $this->setPageTsConfig(self::STORAGE, self::CANVAS_FIXTURE_TSCONFIG);
        $this->add('tt_content', 'content', ['header' => 'Canvas Content', 'CType' => 'text']);
        $this->add('sys_category', 'category', ['title' => 'Canvas Category']);
        $this->add('fe_users', 'user', ['username' => 'canvas_user', 'name' => 'Canvas User']);

        $listRendered = $this->renderList(self::STORAGE, ['displayMode' => 'list']);
        $listTables = $this->renderedTableOrder($listRendered->html);
        self::assertContains('pages', $listTables);
        self::assertContains('tt_content', $listTables);
        self::assertContains('sys_category', $listTables);
        self::assertContains('fe_users', $listTables);

        $canvasRendered = $this->renderList(self::STORAGE, ['displayMode' => 'canvas']);
        self::assertNotNull(
            $this->parseHtml($canvasRendered->html)->querySelector('.module-docheader a[href*="displayMode=canvas"]'),
        );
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
        $saveUrl = $this->asString($config['saveUrl'] ?? null);
        $resetUrl = $this->asString($config['resetUrl'] ?? null);
        self::assertStringContainsString('/records-list-types/canvas-layout/save', $saveUrl);
        self::assertStringContainsString('token=', $saveUrl);
        self::assertStringContainsString('/records-list-types/canvas-layout/reset', $resetUrl);
        self::assertStringContainsString('token=', $resetUrl);
        self::assertSame('selected', $config['relationsMode']);
        self::assertSame([], $payload['notices']);

        $listViewUrl = $this->asString($payload['listViewUrl'] ?? null);
        $listViewQuery = RenderedRecordList::queryOf($listViewUrl);
        self::assertSame((string)self::STORAGE, (string)($listViewQuery['id'] ?? ''));
        self::assertSame('list', $listViewQuery['displayMode'] ?? null);
        self::assertArrayNotHasKey('table', $listViewQuery);
        self::assertArrayNotHasKey('searchTerm', $listViewQuery);

        $zones = $this->asList($payload['zones'] ?? null);
        $canvasTables = array_map(
            fn(array $zone): string => $this->asString($zone['tableName'] ?? null),
            $zones,
        );
        self::assertSame($listTables, $canvasTables);

        // Changing tableDisplayOrder moves both List view and Canvas view identically.
        $this->setPageTsConfig(
            self::STORAGE,
            self::CANVAS_FIXTURE_TSCONFIG . "\nmod.web_list.tableDisplayOrder.fe_users.before = pages",
        );
        $reorderedListTables = $this->renderedTableOrder($this->renderList(self::STORAGE, ['displayMode' => 'list'])->html);
        $reorderedCanvasZones = $this->asList($this->extractCanvasPayload(
            $this->renderList(self::STORAGE, ['displayMode' => 'canvas'])->html,
        )['zones'] ?? null);
        $reorderedCanvasTables = array_map(
            fn(array $zone): string => $this->asString($zone['tableName'] ?? null),
            $reorderedCanvasZones,
        );
        self::assertSame('fe_users', $reorderedListTables[0] ?? null);
        self::assertSame($reorderedListTables, $reorderedCanvasTables);
    }

    #[Test]
    public function canvasRelationsModeIsReadFromTsconfigWithSelectedFallback(): void
    {
        $this->add('tt_content', 'item', ['header' => 'Relations Mode Item', 'CType' => 'text'], self::SECOND_STORAGE);

        foreach (['off' => 'off', 'all' => 'all', 'invalid_value' => 'selected'] as $configured => $expected) {
            $this->setPageTsConfig(
                self::SECOND_STORAGE,
                self::CANVAS_FIXTURE_TSCONFIG . "\nmod.web_list.canvasView.relations = " . $configured,
            );
            $payload = $this->extractCanvasPayload(
                $this->renderList(self::SECOND_STORAGE, ['displayMode' => 'canvas'])->html,
            );
            $config = $this->asAssoc($payload['config'] ?? null);
            self::assertSame($expected, $config['relationsMode']);
        }
    }

    #[Test]
    public function perTypeItemsLimitPerTableControlsTruncationAndWorksForEveryViewType(): void
    {
        $this->setPageTsConfig(
            self::SECOND_STORAGE,
            self::CANVAS_FIXTURE_TSCONFIG . "\n"
            . "mod.web_list.viewMode.itemsLimitPerTable = 4\n"
            . "mod.web_list.viewMode.types.canvas.itemsLimitPerTable = 2\n"
            . 'mod.web_list.viewMode.types.grid.itemsLimitPerTable = 3',
        );

        for ($i = 1; $i <= 5; $i++) {
            $this->add('tt_content', 'c' . $i, ['header' => 'Item ' . $i, 'CType' => 'text'], self::SECOND_STORAGE);
        }
        $this->add('sys_category', 'cat1', ['title' => 'Cat 1'], self::SECOND_STORAGE);
        $this->add('sys_category', 'cat2', ['title' => 'Cat 2'], self::SECOND_STORAGE);

        $canvasPayload = $this->extractCanvasPayload(
            $this->renderList(self::SECOND_STORAGE, ['displayMode' => 'canvas'])->html,
        );
        $zonesByTable = $this->zonesByTable($canvasPayload);

        $contentZone = $zonesByTable['tt_content'];
        self::assertSame(2, $contentZone['shownCount']);
        self::assertSame(5, $contentZone['totalCount']);
        self::assertTrue($contentZone['hasMore']);
        self::assertSame(3, $contentZone['moreCount']);
        $moreQuery = RenderedRecordList::queryOf($this->asString($contentZone['moreUrl'] ?? null));
        self::assertSame((string)self::SECOND_STORAGE, (string)($moreQuery['id'] ?? ''));
        self::assertSame('tt_content', $moreQuery['table'] ?? null);
        self::assertSame('canvas', $moreQuery['displayMode'] ?? null);

        $categoryZone = $zonesByTable['sys_category'];
        self::assertSame(2, $categoryZone['shownCount']);
        self::assertSame(2, $categoryZone['totalCount']);
        self::assertFalse($categoryZone['hasMore']);
        self::assertSame(0, $categoryZone['moreCount']);
        self::assertSame('', $categoryZone['moreUrl']);

        // Generic per-type limit also applies to Grid view (3 instead of global 4).
        $gridRendered = $this->renderList(self::SECOND_STORAGE, ['displayMode' => 'grid']);
        self::assertCount(3, $gridRendered->uids('tt_content'));
    }

    #[Test]
    public function singleTableModeSetsScopePaginationAndPreservesStateInListViewUrl(): void
    {
        $this->setPageTsConfig(
            self::SECOND_STORAGE,
            self::CANVAS_FIXTURE_TSCONFIG . "\nmod.web_list.viewMode.types.canvas.itemsPerPage = 2",
        );

        for ($i = 1; $i <= 5; $i++) {
            $this->add('tt_content', 'm' . $i, ['header' => 'CanvasMatch ' . $i, 'CType' => 'text'], self::SECOND_STORAGE);
        }
        $this->add('tt_content', 'other', ['header' => 'Unrelated Element', 'CType' => 'text'], self::SECOND_STORAGE);

        $rendered = $this->renderList(self::SECOND_STORAGE, [
            'displayMode' => 'canvas',
            'table' => 'tt_content',
            'searchTerm' => 'CanvasMatch',
        ]);
        $payload = $this->extractCanvasPayload($rendered->html);
        $config = $this->asAssoc($payload['config'] ?? null);

        self::assertSame(self::SECOND_STORAGE, $config['pageId']);
        self::assertSame('tt_content', $config['scope']);
        self::assertTrue($config['isSingleTable']);

        $listViewQuery = RenderedRecordList::queryOf($this->asString($payload['listViewUrl'] ?? null));
        self::assertSame((string)self::SECOND_STORAGE, (string)($listViewQuery['id'] ?? ''));
        self::assertSame('list', $listViewQuery['displayMode'] ?? null);
        self::assertSame('tt_content', $listViewQuery['table'] ?? null);
        self::assertSame('CanvasMatch', $listViewQuery['searchTerm'] ?? null);

        $zones = $this->asList($payload['zones'] ?? null);
        self::assertCount(1, $zones);
        $zone = $zones[0];
        self::assertSame('tt_content', $zone['tableName']);
        self::assertSame(2, $zone['shownCount']);
        self::assertSame(5, $zone['totalCount']);
        self::assertFalse($zone['hasMore']);
        self::assertSame(3, $zone['moreCount']);
        self::assertSame('', $zone['moreUrl']);

        $probe = $this->parseHtml($rendered->html)->querySelector('.canvas-zone-probe[data-table="tt_content"]');
        self::assertNotNull($probe);
        self::assertSame('1', $probe->getAttribute('data-current-page'));
        self::assertSame('3', $probe->getAttribute('data-number-of-pages'));
        self::assertSame('1', $probe->getAttribute('data-has-pagination'));
        $paginationQuery = RenderedRecordList::queryOf((string)$probe->getAttribute('data-pagination-url'));
        self::assertSame('tt_content', $paginationQuery['table'] ?? null);
        self::assertSame('canvas', $paginationQuery['displayMode'] ?? null);
    }

    #[Test]
    public function emptyPageYieldsEmptyZonesWithValidConfigAndListViewUrl(): void
    {
        $this->setPageTsConfig(self::SECOND_STORAGE, self::CANVAS_FIXTURE_TSCONFIG);

        $rendered = $this->renderList(self::SECOND_STORAGE, ['displayMode' => 'canvas']);
        $payload = $this->extractCanvasPayload($rendered->html);
        $config = $this->asAssoc($payload['config'] ?? null);

        self::assertSame(self::SECOND_STORAGE, $config['pageId']);
        self::assertSame('*', $config['scope']);
        self::assertFalse($config['isSingleTable']);
        self::assertSame([], $payload['zones']);
        self::assertSame([], $payload['notices']);

        $listViewQuery = RenderedRecordList::queryOf($this->asString($payload['listViewUrl'] ?? null));
        self::assertSame((string)self::SECOND_STORAGE, (string)($listViewQuery['id'] ?? ''));
        self::assertSame('list', $listViewQuery['displayMode'] ?? null);
    }

    #[Test]
    public function recordStatesStateSummaryAndSearchTextUseFixedContextNow(): void
    {
        $fixedNow = 1_780_000_000;
        $this->get(Context::class)->setAspect('date', new DateTimeAspect(new \DateTimeImmutable('@' . $fixedNow)));
        $this->setPageTsConfig(self::SECOND_STORAGE, self::CANVAS_FIXTURE_TSCONFIG);

        $visibleUid = $this->add('tt_content', 'visible', [
            'header' => 'Visible Alpha',
            'bodytext' => '<p>Hello <strong>Canvas</strong></p>',
            'CType' => 'text',
            'hidden' => 0,
            'starttime' => 0,
            'endtime' => 0,
        ], self::SECOND_STORAGE);
        $hiddenUid = $this->add('tt_content', 'hidden', [
            'header' => 'Hidden Plain',
            'CType' => 'text',
            'hidden' => 1,
        ], self::SECOND_STORAGE);
        $scheduledUid = $this->add('tt_content', 'scheduled', [
            'header' => 'Scheduled Record',
            'CType' => 'text',
            'hidden' => 0,
            'starttime' => $fixedNow + 3600,
        ], self::SECOND_STORAGE);
        $expiredUid = $this->add('tt_content', 'expired', [
            'header' => 'Expired Record',
            'CType' => 'text',
            'hidden' => 0,
            'endtime' => $fixedNow - 3600,
        ], self::SECOND_STORAGE);
        $hiddenScheduledUid = $this->add('tt_content', 'hiddenScheduled', [
            'header' => 'Hidden Scheduled',
            'CType' => 'text',
            'hidden' => 1,
            'starttime' => $fixedNow + 7200,
        ], self::SECOND_STORAGE);
        $hiddenExpiredUid = $this->add('tt_content', 'hiddenExpired', [
            'header' => 'Hidden Expired',
            'CType' => 'text',
            'hidden' => 1,
            'endtime' => $fixedNow - 7200,
        ], self::SECOND_STORAGE);

        $payload = $this->extractCanvasPayload(
            $this->renderList(self::SECOND_STORAGE, ['displayMode' => 'canvas'])->html,
        );
        $zone = $this->zonesByTable($payload)['tt_content'];
        $recordsByCardId = $this->recordsByCardId($zone);

        self::assertSame([
            'visible' => 1,
            'hidden' => 3,
            'scheduled' => 1,
            'expired' => 1,
            'workspace' => 0,
        ], $zone['stateSummary']);

        $visible = $recordsByCardId['tt_content:' . $visibleUid];
        self::assertSame('visible', $visible['state']);
        self::assertSame('visible', $visible['stateWhenShown']);
        self::assertSame(0, $visible['relationCount']);
        self::assertSame([], $visible['related']);
        $searchText = $this->asString($visible['searchText'] ?? null);
        self::assertStringContainsString('visible alpha', $searchText);
        self::assertStringContainsString('hello canvas', $searchText);
        self::assertStringContainsString((string)$visibleUid, $searchText);
        self::assertStringNotContainsString('<strong>', $searchText);

        self::assertSame('hidden', $recordsByCardId['tt_content:' . $hiddenUid]['state']);
        self::assertSame('visible', $recordsByCardId['tt_content:' . $hiddenUid]['stateWhenShown']);

        self::assertSame('scheduled', $recordsByCardId['tt_content:' . $scheduledUid]['state']);
        self::assertSame('scheduled', $recordsByCardId['tt_content:' . $scheduledUid]['stateWhenShown']);

        self::assertSame('expired', $recordsByCardId['tt_content:' . $expiredUid]['state']);
        self::assertSame('expired', $recordsByCardId['tt_content:' . $expiredUid]['stateWhenShown']);

        self::assertSame('hidden', $recordsByCardId['tt_content:' . $hiddenScheduledUid]['state']);
        self::assertSame('scheduled', $recordsByCardId['tt_content:' . $hiddenScheduledUid]['stateWhenShown']);

        self::assertSame('hidden', $recordsByCardId['tt_content:' . $hiddenExpiredUid]['state']);
        self::assertSame('expired', $recordsByCardId['tt_content:' . $hiddenExpiredUid]['stateWhenShown']);
    }

    #[Test]
    public function workspaceVersionMovePointerAndNewRecordProduceStableCardIdsAndWorkspaceSummary(): void
    {
        $this->setPageTsConfig(self::SECOND_STORAGE, self::CANVAS_FIXTURE_TSCONFIG);

        $liveUnchangedUid = $this->add('tt_content', 'unchanged', [
            'header' => 'Live Unchanged',
            'CType' => 'text',
        ], self::SECOND_STORAGE);
        $liveModifiedUid = $this->add('tt_content', 'modified', [
            'header' => 'Live Before Change',
            'CType' => 'text',
        ], self::SECOND_STORAGE);
        $liveMovedUid = $this->add('tt_content', 'moved', [
            'header' => 'Live Moved Here',
            'CType' => 'text',
        ], self::STORAGE);

        $this->switchWorkspace(self::WORKSPACE);

        $this->modifyRecord('tt_content', $liveModifiedUid, ['header' => 'Changed In Workspace']);
        $this->moveRecord('tt_content', $liveMovedUid, self::SECOND_STORAGE);
        $workspaceNewUid = $this->add('tt_content', 'wsNew', [
            'header' => 'New In Workspace',
            'CType' => 'text',
        ], self::SECOND_STORAGE);

        $payload = $this->extractCanvasPayload(
            $this->renderList(self::SECOND_STORAGE, ['displayMode' => 'canvas'])->html,
        );
        $zone = $this->zonesByTable($payload)['tt_content'];
        $recordsByCardId = $this->recordsByCardId($zone);

        self::assertCount(4, $recordsByCardId);
        self::assertArrayHasKey('tt_content:' . $liveUnchangedUid, $recordsByCardId);
        self::assertArrayHasKey('tt_content:' . $liveModifiedUid, $recordsByCardId);
        self::assertArrayHasKey('tt_content:' . $liveMovedUid, $recordsByCardId);
        self::assertArrayHasKey('tt_content:' . $workspaceNewUid, $recordsByCardId);

        self::assertNull($recordsByCardId['tt_content:' . $liveUnchangedUid]['workspaceState']);
        self::assertSame('changed', $recordsByCardId['tt_content:' . $liveModifiedUid]['workspaceState']);
        self::assertSame('Changed In Workspace', $recordsByCardId['tt_content:' . $liveModifiedUid]['title']);
        self::assertSame('move', $recordsByCardId['tt_content:' . $liveMovedUid]['workspaceState']);
        self::assertSame('new', $recordsByCardId['tt_content:' . $workspaceNewUid]['workspaceState']);

        self::assertSame([
            'visible' => 4,
            'hidden' => 0,
            'scheduled' => 0,
            'expired' => 0,
            'workspace' => 3,
        ], $zone['stateSummary']);
    }

    #[Test]
    public function filterUrlAndActiveFilterCountReflectConfiguredAndSubmittedFilters(): void
    {
        $this->setPageTsConfig(
            self::SECOND_STORAGE,
            self::CANVAS_FIXTURE_TSCONFIG . "\nmod.web_list.filters.table.sys_category.enabled = 0",
        );

        $this->add('tt_content', 'match', ['header' => 'FilterTarget', 'CType' => 'text', 'hidden' => 0], self::SECOND_STORAGE);
        $this->add('tt_content', 'other', ['header' => 'OtherItem', 'CType' => 'text', 'hidden' => 1], self::SECOND_STORAGE);
        $this->add('sys_category', 'cat', ['title' => 'No Filters Category'], self::SECOND_STORAGE);

        // All-tables canvas: tt_content has filters, sys_category does not.
        $allTablesPayload = $this->extractCanvasPayload(
            $this->renderList(self::SECOND_STORAGE, ['displayMode' => 'canvas'])->html,
        );
        $zonesByTable = $this->zonesByTable($allTablesPayload);

        $contentFilterUrl = $this->asString($zonesByTable['tt_content']['filterUrl'] ?? null);
        $filterQuery = RenderedRecordList::queryOf($contentFilterUrl);
        self::assertSame((string)self::SECOND_STORAGE, (string)($filterQuery['id'] ?? ''));
        self::assertSame('tt_content', $filterQuery['table'] ?? null);
        self::assertSame('canvas', $filterQuery['displayMode'] ?? null);
        self::assertSame('1', $filterQuery['filters'] ?? null);
        self::assertSame(0, $this->asAssoc($zonesByTable['tt_content']['filters'] ?? null)['activeCount']);

        self::assertSame('', $zonesByTable['sys_category']['filterUrl']);
        self::assertSame(0, $this->asAssoc($zonesByTable['sys_category']['filters'] ?? null)['activeCount']);

        // Single-table canvas with two valid configured filters and one unknown filter id.
        $filteredPayload = $this->extractCanvasPayload($this->renderList(self::SECOND_STORAGE, [
            'displayMode' => 'canvas',
            'table' => 'tt_content',
            'filters' => '1',
            'recordFilters' => [
                'tt_content' => [
                    'title' => 'FilterTarget',
                    'hidden' => '0',
                    'unknownFilter' => 'ignored',
                ],
            ],
        ])->html);
        $filteredZone = $this->zonesByTable($filteredPayload)['tt_content'];

        self::assertSame(1, $filteredZone['shownCount']);
        self::assertSame(2, $this->asAssoc($filteredZone['filters'] ?? null)['activeCount']);
        self::assertNotSame('', $filteredZone['filterUrl']);
    }

    #[Test]
    public function disableSingleTableViewClearsMoreUrlFilterUrlAndHeadingLink(): void
    {
        $this->setPageTsConfig(
            self::SECOND_STORAGE,
            self::CANVAS_FIXTURE_TSCONFIG . "\n"
            . "mod.web_list.disableSingleTableView = 1\n"
            . 'mod.web_list.viewMode.types.canvas.itemsLimitPerTable = 1',
        );

        $this->add('tt_content', 'first', ['header' => 'First', 'CType' => 'text'], self::SECOND_STORAGE);
        $this->add('tt_content', 'second', ['header' => 'Second', 'CType' => 'text'], self::SECOND_STORAGE);
        $this->add('tt_content', 'third', ['header' => 'Third', 'CType' => 'text'], self::SECOND_STORAGE);

        $rendered = $this->renderList(self::SECOND_STORAGE, ['displayMode' => 'canvas']);
        $zone = $this->zonesByTable($this->extractCanvasPayload($rendered->html))['tt_content'];

        self::assertTrue($zone['hasMore']);
        self::assertSame(2, $zone['moreCount']);
        self::assertSame('', $zone['moreUrl']);
        self::assertSame('', $zone['filterUrl']);

        $probe = $this->parseHtml($rendered->html)->querySelector('.canvas-zone-probe[data-table="tt_content"]');
        self::assertNotNull($probe);
        self::assertSame('', $probe->getAttribute('data-heading-link-url'));
    }

    #[Test]
    public function pageTranslationsUseCoreRendererInCanvasMode(): void
    {
        $this->setPageTsConfig(self::SECOND_STORAGE, self::CANVAS_FIXTURE_TSCONFIG);
        $this->localizeRecord('pages', self::SECOND_STORAGE, self::GERMAN);
        $this->add('tt_content', 'item', ['header' => 'Translated Page Content', 'CType' => 'text'], self::SECOND_STORAGE);

        // Select default + German so the page translations block is populated.
        $this->backendUser()->pushModuleData('records', ['languages' => [0, self::GERMAN]]);

        $canvasRendered = $this->renderList(self::SECOND_STORAGE, ['displayMode' => 'canvas']);
        $canvasDocument = $this->parseHtml($canvasRendered->html);

        // CanvasView.html renders once (for the main list), never for page translations.
        self::assertSame(1, $canvasDocument->querySelectorAll('#canvas-fixture-root')->length);
        self::assertNull($canvasDocument->querySelector('.records-list-types-page-translations'));
        // Core's DatabaseRecordList rendered the page translation table directly.
        self::assertNotNull($canvasDocument->querySelector('tr.t3js-entity[data-table="pages"]'));

        // Contrast: Grid view still renders page translations through the extension wrapper.
        $gridRendered = $this->renderList(self::SECOND_STORAGE, ['displayMode' => 'grid']);
        self::assertNotNull($this->parseHtml($gridRendered->html)->querySelector('.records-list-types-page-translations'));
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

        $rendered = $this->renderList(self::SECOND_STORAGE, [
            'displayMode' => 'grid',
            'table' => 'tt_content',
        ]);
        $probe = $this->parseHtml($rendered->html)->querySelector('#event-probe-root');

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
            $id = (string)$element->getAttribute('id');
            $tables[] = substr($id, strlen('t3-table-'));
        }

        return $tables;
    }

    #[Test]
    public function canvasCardsAndSearchTextOmitUnreadableExcludeFields(): void
    {
        $this->setPageTsConfig(self::SECOND_STORAGE, self::CANVAS_FIXTURE_TSCONFIG);
        $secretPageUid = $this->add('pages', 'secretCanvasPage', [
            'title' => 'Visible Canvas Page',
            'abstract' => 'Confidential Canvas Abstract',
            'doktype' => 1,
            'perms_everybody' => 31,
        ], self::SECOND_STORAGE);

        $editor = $this->logIn(self::EDITOR);
        $editor->groupData['tables_select'] = 'pages';
        $editor->groupData['non_exclude_fields'] = '';

        $restrictedPayload = $this->extractCanvasPayload(
            $this->renderList(self::SECOND_STORAGE, ['displayMode' => 'canvas'])->html,
        );
        $restrictedRecord = $this->recordsByCardId($this->zonesByTable($restrictedPayload)['pages'])['pages:' . $secretPageUid];

        self::assertSame('Visible Canvas Page', $restrictedRecord['title']);
        self::assertStringNotContainsString('confidential canvas abstract', strtolower($this->asString($restrictedRecord['searchText'] ?? null)));
        self::assertArrayNotHasKey('abstract', $this->asAssoc($restrictedRecord['displayValues'] ?? null));
        self::assertArrayNotHasKey('abstract', $this->asAssoc($restrictedRecord['rawRecord'] ?? null));

        $editor->groupData['non_exclude_fields'] = 'pages:abstract';
        $grantedPayload = $this->extractCanvasPayload(
            $this->renderList(self::SECOND_STORAGE, ['displayMode' => 'canvas'])->html,
        );
        $grantedRecord = $this->recordsByCardId($this->zonesByTable($grantedPayload)['pages'])['pages:' . $secretPageUid];

        self::assertStringContainsString('confidential canvas abstract', strtolower($this->asString($grantedRecord['searchText'] ?? null)));
        self::assertArrayHasKey('abstract', $this->asAssoc($grantedRecord['displayValues'] ?? null));
    }

    #[Test]
    public function canvasEditorPreservesVisibilityStatesWithoutExposingExcludeFieldsInRawRecord(): void
    {
        $fixedNow = 1_780_000_000;
        $this->get(Context::class)->setAspect('date', new DateTimeAspect(new \DateTimeImmutable('@' . $fixedNow)));
        $this->setPageTsConfig(self::SECOND_STORAGE, self::CANVAS_FIXTURE_TSCONFIG);

        $hiddenUid = $this->add('tt_content', 'editorHidden', [
            'header' => 'Hidden For Editor',
            'subheader' => 'Secret Subheader',
            'CType' => 'text',
            'hidden' => 1,
            'starttime' => $fixedNow + 3600,
        ], self::SECOND_STORAGE);
        $scheduledUid = $this->add('tt_content', 'editorScheduled', [
            'header' => 'Scheduled For Editor',
            'CType' => 'text',
            'hidden' => 0,
            'starttime' => $fixedNow + 3600,
        ], self::SECOND_STORAGE);
        $expiredUid = $this->add('tt_content', 'editorExpired', [
            'header' => 'Expired For Editor',
            'CType' => 'text',
            'hidden' => 0,
            'endtime' => $fixedNow - 3600,
        ], self::SECOND_STORAGE);

        $editor = $this->logIn(self::EDITOR);
        $editor->groupData['tables_select'] = 'pages,tt_content';
        $editor->groupData['non_exclude_fields'] = '';

        $payload = $this->extractCanvasPayload(
            $this->renderList(self::SECOND_STORAGE, ['displayMode' => 'canvas'])->html,
        );
        $zone = $this->zonesByTable($payload)['tt_content'];
        $records = $this->recordsByCardId($zone);

        self::assertSame('hidden', $records['tt_content:' . $hiddenUid]['state']);
        self::assertSame('scheduled', $records['tt_content:' . $hiddenUid]['stateWhenShown']);
        self::assertSame('scheduled', $records['tt_content:' . $scheduledUid]['state']);
        self::assertSame('expired', $records['tt_content:' . $expiredUid]['state']);

        foreach ($records as $record) {
            $raw = $this->asAssoc($record['rawRecord'] ?? null);
            self::assertArrayNotHasKey('hidden', $raw);
            self::assertArrayNotHasKey('starttime', $raw);
            self::assertArrayNotHasKey('endtime', $raw);
            self::assertArrayNotHasKey('subheader', $raw);
        }
    }

    #[Test]
    public function listViewUrlPreservesFiltersSearchLevelsSortingAndPaging(): void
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

        // 1. Descending sort on page 2 -> [Alpha D, Alpha C] on page 1, [Alpha B, Alpha A] on page 2.
        $renderedDesc = $this->renderList(self::SECOND_STORAGE, [
            'displayMode' => 'canvas',
            'table' => 'tt_content',
            'searchTerm' => 'Alpha',
            'search_levels' => '2',
            'filters' => '1',
            'pointer' => ['tt_content' => '2'],
            'recordFilters' => ['tt_content' => ['hidden' => '0']],
            'sort' => ['tt_content' => ['field' => 'header', 'direction' => 'desc']],
            'sortingMode' => ['tt_content' => 'field'],
        ]);

        $payloadDesc = $this->extractCanvasPayload($renderedDesc->html);
        $canvasDescUids = array_map(
            static fn(array $r): int => is_numeric($r['uid'] ?? null) ? (int)$r['uid'] : 0,
            $this->asList($this->zonesByTable($payloadDesc)['tt_content']['records'] ?? null),
        );
        self::assertSame([$uidB, $uidA], $canvasDescUids);

        $listViewUrlDesc = $this->asString($payloadDesc['listViewUrl'] ?? null);
        self::assertNotSame('', $listViewUrlDesc);

        $queryDesc = [];
        parse_str((string)parse_url($listViewUrlDesc, PHP_URL_QUERY), $queryDesc);

        self::assertSame((string)self::SECOND_STORAGE, $queryDesc['id'] ?? null);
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

        $followedDescQuery = $this->asAssoc($queryDesc);
        unset($followedDescQuery['id']);
        $followedDesc = $this->renderList(self::SECOND_STORAGE, $followedDescQuery);
        self::assertSame([$uidB, $uidA], $followedDesc->uids('tt_content'));

        // 2. Ascending sort on page 2 -> [Alpha A, Alpha B] on page 1, [Alpha C, Alpha D] on page 2.
        $renderedAsc = $this->renderList(self::SECOND_STORAGE, [
            'displayMode' => 'canvas',
            'table' => 'tt_content',
            'searchTerm' => 'Alpha',
            'search_levels' => '2',
            'filters' => '1',
            'pointer' => ['tt_content' => '2'],
            'recordFilters' => ['tt_content' => ['hidden' => '0']],
            'sort' => ['tt_content' => ['field' => 'header', 'direction' => 'asc']],
            'sortingMode' => ['tt_content' => 'field'],
        ]);
        $listViewUrlAsc = $this->asString($this->extractCanvasPayload($renderedAsc->html)['listViewUrl'] ?? null);
        $queryAsc = [];
        parse_str((string)parse_url($listViewUrlAsc, PHP_URL_QUERY), $queryAsc);

        self::assertSame('2', $queryAsc['pointer'] ?? null);
        self::assertSame('header', $queryAsc['sortField'] ?? null);
        self::assertSame('0', $queryAsc['sortRev'] ?? null);
        self::assertArrayNotHasKey('sort', $queryAsc);
        self::assertArrayNotHasKey('sortingMode', $queryAsc);

        $followedAscQuery = $this->asAssoc($queryAsc);
        unset($followedAscQuery['id']);
        $followedAsc = $this->renderList(self::SECOND_STORAGE, $followedAscQuery);
        self::assertSame([$uidC, $uidD], $followedAsc->uids('tt_content'));

        // 3. Manual sorting mode omits sortField/sortRev so core List view preserves manual ordering.
        $renderedManual = $this->renderList(self::SECOND_STORAGE, [
            'displayMode' => 'canvas',
            'table' => 'tt_content',
            'sortingMode' => ['tt_content' => 'manual'],
        ]);
        $queryManual = [];
        parse_str(
            (string)parse_url(
                $this->asString($this->extractCanvasPayload($renderedManual->html)['listViewUrl'] ?? null),
                PHP_URL_QUERY,
            ),
            $queryManual,
        );
        self::assertArrayNotHasKey('sortField', $queryManual);
        self::assertArrayNotHasKey('sortRev', $queryManual);
        self::assertArrayNotHasKey('sort', $queryManual);
        self::assertArrayNotHasKey('sortingMode', $queryManual);

        // 3b. A reversed manual order is passed on, so the List view shows the order the canvas showed.
        $renderedManualDesc = $this->renderList(self::SECOND_STORAGE, [
            'displayMode' => 'canvas',
            'table' => 'tt_content',
            'sort' => ['tt_content' => ['direction' => 'desc']],
            'sortingMode' => ['tt_content' => 'manual'],
        ]);
        $payloadManualDesc = $this->extractCanvasPayload($renderedManualDesc->html);
        $canvasOrder = [];
        $zonesManualDesc = is_array($payloadManualDesc['zones'] ?? null) ? $payloadManualDesc['zones'] : [];
        $firstZone = is_array($zonesManualDesc[0] ?? null) ? $zonesManualDesc[0] : [];
        foreach (is_array($firstZone['records'] ?? null) ? $firstZone['records'] : [] as $card) {
            if (is_array($card) && is_numeric($card['uid'] ?? null)) {
                $canvasOrder[] = (int)$card['uid'];
            }
        }
        self::assertCount(2, $canvasOrder, 'The canvas shows the first page of the reversed manual order.');
        $queryManualDesc = [];
        parse_str(
            (string)parse_url($this->asString($payloadManualDesc['listViewUrl'] ?? null), PHP_URL_QUERY),
            $queryManualDesc,
        );
        self::assertSame('sorting', $queryManualDesc['sortField'] ?? null);
        self::assertSame('1', $queryManualDesc['sortRev'] ?? null);
        self::assertArrayNotHasKey('sort', $queryManualDesc);
        self::assertArrayNotHasKey('sortingMode', $queryManualDesc);

        $followedManualDescQuery = $this->asAssoc($queryManualDesc);
        unset($followedManualDescQuery['id']);
        self::assertSame(
            $canvasOrder,
            $this->renderList(self::SECOND_STORAGE, $followedManualDescQuery)->uids('tt_content'),
        );

        // 4. Unreadable exclude sort field for a non-admin editor is dropped, not forwarded to List view.
        $editor = $this->logIn(self::EDITOR);
        $editor->groupData['tables_select'] = 'pages,tt_content';
        $editor->groupData['non_exclude_fields'] = '';

        $renderedForbiddenSort = $this->renderList(self::SECOND_STORAGE, [
            'displayMode' => 'canvas',
            'table' => 'tt_content',
            'sort' => ['tt_content' => ['field' => 'subheader', 'direction' => 'desc']],
            'sortingMode' => ['tt_content' => 'field'],
        ]);
        $queryForbidden = [];
        parse_str(
            (string)parse_url(
                $this->asString($this->extractCanvasPayload($renderedForbiddenSort->html)['listViewUrl'] ?? null),
                PHP_URL_QUERY,
            ),
            $queryForbidden,
        );
        self::assertArrayNotHasKey('sortField', $queryForbidden);
        self::assertArrayNotHasKey('sortRev', $queryForbidden);
        self::assertArrayNotHasKey('sort', $queryForbidden);
        self::assertArrayNotHasKey('sortingMode', $queryForbidden);
    }

    /**
     * @return array<string, mixed>
     */
    private function extractCanvasPayload(string $html): array
    {
        $raw = $this->extractRawScriptContent($html, '#canvas-payload');
        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

        return $this->asAssoc($decoded);
    }

    #[Test]
    public function singleTableListViewUrlTranslatesPaginationPageAndDocHeaderStripsAlternativeArrayParams(): void
    {
        $this->setPageTsConfig(
            self::SECOND_STORAGE,
            self::CANVAS_FIXTURE_TSCONFIG
            . "\nmod.web_list.viewMode.types.canvas.itemsPerPage = 2"
            . "\nmod.web_list.itemsLimitSingleTable = 4",
        );

        for ($i = 1; $i <= 6; $i++) {
            $this->add('tt_content', 'p' . $i, ['header' => 'PageItem ' . $i, 'CType' => 'text'], self::SECOND_STORAGE);
        }

        // Canvas page 3 (itemsPerPage=2) starts at zero-based item index 4,
        // which lands on page 2 of core List view (itemsLimitSingleTable=4).
        $rendered = $this->renderList(self::SECOND_STORAGE, [
            'displayMode' => 'canvas',
            'table' => 'tt_content',
            'pointer' => ['tt_content' => 3],
            'sort' => ['tt_content' => ['field' => 'header', 'direction' => 'desc']],
            'sortingMode' => ['tt_content' => 'field'],
        ]);
        $payload = $this->extractCanvasPayload($rendered->html);
        $listViewQuery = RenderedRecordList::queryOf($this->asString($payload['listViewUrl'] ?? null));
        self::assertSame('list', $listViewQuery['displayMode'] ?? null);
        self::assertSame('tt_content', $listViewQuery['table'] ?? null);
        self::assertSame('2', (string)($listViewQuery['pointer'] ?? ''));

        // DocHeader "List" dropdown item must strip alternative-view array parameters.
        $listModeLink = $this->parseHtml($rendered->html)
            ->querySelector('.module-docheader a[href*="displayMode=list"]');
        self::assertNotNull($listModeLink);
        $docHeaderListQuery = RenderedRecordList::queryOf((string)$listModeLink->getAttribute('href'));
        self::assertSame('list', $docHeaderListQuery['displayMode'] ?? null);
        self::assertSame('tt_content', $docHeaderListQuery['table'] ?? null);
        self::assertArrayNotHasKey('pointer', $docHeaderListQuery);
        self::assertArrayNotHasKey('sort', $docHeaderListQuery);
        self::assertArrayNotHasKey('sortingMode', $docHeaderListQuery);
    }

    #[Test]
    public function canvasConfigExposesUserIdWorkspaceStateAndVersionedTables(): void
    {
        $this->setPageTsConfig(self::SECOND_STORAGE, self::CANVAS_FIXTURE_TSCONFIG);
        $this->add('tt_content', 'wsitem', ['header' => 'Workspace Config Item', 'CType' => 'text'], self::SECOND_STORAGE);

        $livePayload = $this->extractCanvasPayload(
            $this->renderList(self::SECOND_STORAGE, ['displayMode' => 'canvas'])->html,
        );
        $liveConfig = $this->asAssoc($livePayload['config'] ?? null);
        self::assertSame(self::ADMIN, $liveConfig['userId']);
        self::assertFalse($liveConfig['inWorkspace']);
        self::assertIsArray($liveConfig['versionedTables'] ?? null);
        self::assertContains('tt_content', $liveConfig['versionedTables']);

        $this->switchWorkspace(self::WORKSPACE);
        $wsPayload = $this->extractCanvasPayload(
            $this->renderList(self::SECOND_STORAGE, ['displayMode' => 'canvas'])->html,
        );
        $wsConfig = $this->asAssoc($wsPayload['config'] ?? null);
        self::assertSame(self::ADMIN, $wsConfig['userId']);
        self::assertTrue($wsConfig['inWorkspace']);
        self::assertIsArray($wsConfig['versionedTables'] ?? null);
        self::assertContains('tt_content', $wsConfig['versionedTables']);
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
