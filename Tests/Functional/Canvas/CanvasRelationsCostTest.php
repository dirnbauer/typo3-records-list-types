<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Tests\Functional\Canvas;

use PHPUnit\Framework\Attributes\Test;
use Webconsulting\RecordsListTypes\Controller\RecordListController;
use Webconsulting\RecordsListTypes\Service\ViewTypeRegistry;
use Webconsulting\RecordsListTypes\Tests\Functional\Filter\AbstractRecordFilterTestCase;
use Webconsulting\RecordsListTypes\Tests\Functional\Filter\Fixtures\QueryLog\QueryLog;
use Webconsulting\RecordsListTypes\Tests\Functional\Filter\Fixtures\QueryLog\QueryLogMiddleware;

/**
 * Verifies query cost invariants for Canvas relations:
 * - `relations = off` runs zero relation queries and returns empty results.
 * - `relations = selected` adds a constant number of queries independent of
 *   card count and table count (1 sys_refindex query in LIVE; in a workspace
 *   2 sys_refindex queries — target-filtered relations + distinct overridden
 *   fields — and +1 per MM table involved).
 * - Popular categories referenced by many off-canvas records do not fetch
 *   off-canvas `sys_refindex` rows.
 */
final class CanvasRelationsCostTest extends AbstractRecordFilterTestCase
{
    private const string CANVAS_FIXTURE_TSCONFIG = <<<'TS'
mod.web_list.viewMode.allowed := addToList(canvas)
mod.web_list.viewMode.types.canvas.templateRootPath = EXT:test_canvas_fixture/Resources/Private/Templates/
mod.web_list.viewMode.types.canvas.itemsLimitPerTable = 50
TS;

    private const string CANVAS_ITEM_TABLE = 'tx_testcanvasfixture_item';

    protected array $testExtensionsToLoad = [
        'webconsulting/records-list-types',
        __DIR__ . '/../Filter/Fixtures/Extensions/test_filter_fixture',
        __DIR__ . '/../Fixtures/Extensions/test_canvas_fixture',
    ];

    protected array $configurationToUseInTestInstance = [
        'DB' => [
            'globalDriverMiddlewares' => [
                'records-list-types/query-log' => [
                    'target' => QueryLogMiddleware::class,
                ],
            ],
        ],
    ];

    protected function setPageTsConfig(int $pageId, string $tsConfig): void
    {
        parent::setPageTsConfig($pageId, $tsConfig);
        $this->get(ViewTypeRegistry::class)->clearCache();
    }

    #[Test]
    public function relationsOffIssuesNoRelationQueriesAndReturnsEmptyResults(): void
    {
        $this->setPageTsConfig(
            self::SECOND_STORAGE,
            self::CANVAS_FIXTURE_TSCONFIG . "\nmod.web_list.canvasView.relations = off",
        );

        $cat = $this->add('sys_category', 'cat', ['title' => 'Cat'], self::SECOND_STORAGE);
        $this->add('tt_content', 'c1', [
            'header' => 'Content 1',
            'CType' => 'text',
            'categories' => (string)$cat,
        ], self::SECOND_STORAGE);

        foreach ([self::LIVE, self::WORKSPACE] as $workspace) {
            $measured = $this->measureCanvas($workspace, self::SECOND_STORAGE);

            self::assertSame(0, $measured['perTable']['sys_refindex'] ?? 0, 'No sys_refindex query when relations = off.');
            self::assertSame(0, $measured['perTable']['sys_category_record_mm'] ?? 0, 'No MM query when relations = off.');
            self::assertSame([], $measured['links']);
            foreach ($measured['records'] as $record) {
                self::assertSame(0, $record['relationCount']);
                self::assertSame([], $record['related']);
            }
        }
    }

    #[Test]
    public function relationQueryCountDoesNotGrowWithCardCountOrTableCount(): void
    {
        // Phase 1: small page — 2 tables (sys_category, tt_content), 4 cards total.
        $this->setPageTsConfig(self::SECOND_STORAGE, self::CANVAS_FIXTURE_TSCONFIG);

        $cat1 = $this->add('sys_category', 'cat1', ['title' => 'Category 1'], self::SECOND_STORAGE);
        $cat2 = $this->add('sys_category', 'cat2', ['title' => 'Category 2', 'parent' => $cat1], self::SECOND_STORAGE);
        $this->add('tt_content', 'c1', ['header' => 'Content 1', 'CType' => 'text', 'categories' => (string)$cat1], self::SECOND_STORAGE);
        $this->add('tt_content', 'c2', ['header' => 'Content 2', 'CType' => 'text', 'categories' => (string)$cat2], self::SECOND_STORAGE);

        $smallLive = $this->measureCanvas(self::LIVE, self::SECOND_STORAGE);
        $smallWs = $this->measureCanvas(self::WORKSPACE, self::SECOND_STORAGE);

        self::assertSame(1, $smallLive['perTable']['sys_refindex'] ?? 0);
        self::assertSame(0, $smallLive['perTable']['sys_category_record_mm'] ?? 0);
        self::assertSame(2, $smallWs['perTable']['sys_refindex'] ?? 0);
        self::assertSame(1, $smallWs['perTable']['sys_category_record_mm'] ?? 0);
        self::assertCount(3, $smallLive['links']);
        self::assertCount(3, $smallWs['links']);

        // Phase 2: grow to 4 tables (add tx_testfilterfixture_item and tx_testcanvasfixture_item,
        // all sharing sys_category_record_mm) and 34 cards total.
        for ($i = 3; $i <= 12; $i++) {
            $this->add('tt_content', 'c' . $i, ['header' => 'Content ' . $i, 'CType' => 'text', 'categories' => (string)$cat1], self::SECOND_STORAGE);
        }
        for ($i = 1; $i <= 10; $i++) {
            $this->add(self::ITEM_TABLE, 'filterItem' . $i, [
                'internal_code' => 'FI-' . $i,
                'name' => 'Filter Item ' . $i,
                'categories' => (string)$cat1,
            ], self::SECOND_STORAGE);
            $this->add(self::CANVAS_ITEM_TABLE, 'canvasItem' . $i, [
                'title' => 'Canvas Item ' . $i,
                'categories' => (string)$cat2,
            ], self::SECOND_STORAGE);
        }

        $largeLive = $this->measureCanvas(self::LIVE, self::SECOND_STORAGE);
        $largeWs = $this->measureCanvas(self::WORKSPACE, self::SECOND_STORAGE);

        // Compare against relations = off on the exact same large page to prove the total added delta.
        $this->setPageTsConfig(
            self::SECOND_STORAGE,
            self::CANVAS_FIXTURE_TSCONFIG . "\nmod.web_list.canvasView.relations = off",
        );
        $largeLiveOff = $this->measureCanvas(self::LIVE, self::SECOND_STORAGE);
        $largeWsOff = $this->measureCanvas(self::WORKSPACE, self::SECOND_STORAGE);

        self::assertCount(34, $largeLive['records']);
        self::assertCount(33, $largeLive['links']);
        self::assertCount(33, $largeWs['links']);

        self::assertSame(1, $largeLive['perTable']['sys_refindex'] ?? 0);
        self::assertSame(0, $largeLive['perTable']['sys_category_record_mm'] ?? 0);
        self::assertSame(1, $largeLive['total'] - $largeLiveOff['total'], 'LIVE relations must add exactly 1 query.');

        self::assertSame(2, $largeWs['perTable']['sys_refindex'] ?? 0);
        self::assertSame(1, $largeWs['perTable']['sys_category_record_mm'] ?? 0);
        self::assertSame(3, $largeWs['total'] - $largeWsOff['total'], 'Workspace relations with 1 MM table must add exactly 3 queries.');
    }

    #[Test]
    public function popularCategoryDoesNotFetchOffCanvasReferenceIndexRows(): void
    {
        $this->setPageTsConfig(self::SECOND_STORAGE, self::CANVAS_FIXTURE_TSCONFIG);

        // One popular category and one referencing content element on the canvas page.
        $popularCategory = $this->add('sys_category', 'popular', ['title' => 'Popular Category'], self::SECOND_STORAGE);
        $onCanvasContent = $this->add('tt_content', 'onCanvas', [
            'header' => 'On Canvas',
            'CType' => 'text',
            'categories' => (string)$popularCategory,
        ], self::SECOND_STORAGE);

        // 40 off-canvas tt_content records on another page all referencing the same category.
        for ($i = 1; $i <= 40; $i++) {
            $this->add('tt_content', 'offCanvas' . $i, [
                'header' => 'Off Canvas ' . $i,
                'CType' => 'text',
                'categories' => (string)$popularCategory,
            ], self::STORAGE);
        }

        // Also create workspace versions for 10 off-canvas records referencing the same category.
        $this->switchWorkspace(self::WORKSPACE);
        for ($i = 1; $i <= 10; $i++) {
            $this->add('tt_content', 'wsOffCanvas' . $i, [
                'header' => 'WS Off Canvas ' . $i,
                'CType' => 'text',
                'categories' => (string)$popularCategory,
            ], self::STORAGE);
        }
        $this->switchWorkspace(self::LIVE);

        $live = $this->measureCanvas(self::LIVE, self::SECOND_STORAGE);
        self::assertSame([
            ['tt_content:' . $onCanvasContent, 'sys_category:' . $popularCategory, 'Categories'],
        ], $live['links']);
        self::assertSame(1, $live['perTable']['sys_refindex'] ?? 0);
        self::assertSame(
            1,
            $live['rowsPerTable']['sys_refindex'] ?? 0,
            'LIVE sys_refindex query must only fetch on-canvas target rows, not the 40 off-canvas references.',
        );

        $ws = $this->measureCanvas(self::WORKSPACE, self::SECOND_STORAGE);
        self::assertSame([
            ['tt_content:' . $onCanvasContent, 'sys_category:' . $popularCategory, 'Categories'],
        ], $ws['links']);
        self::assertLessThanOrEqual(
            3,
            $ws['rowsPerTable']['sys_refindex'] ?? 0,
            'Workspace sys_refindex queries must not load the 50 off-canvas references of the popular category.',
        );
    }

    /**
     * @return array{
     *     total: int,
     *     perTable: array<string, int>,
     *     rowsPerTable: array<string, int>,
     *     links: list<mixed>,
     *     records: list<array<string, mixed>>,
     * }
     */
    private function measureCanvas(int $workspace, int $pageId): array
    {
        $this->switchWorkspace($workspace);
        $request = $this->createListRequest($pageId, ['displayMode' => 'canvas']);
        $controller = $this->get(RecordListController::class);
        self::assertInstanceOf(RecordListController::class, $controller);

        QueryLog::start();
        $response = $controller->mainAction($request);
        $entries = QueryLog::stopWithRowCounts();
        $statements = array_map(static fn(array $entry): string => $entry['sql'], $entries);
        $this->switchWorkspace(self::LIVE);

        self::assertSame(200, $response->getStatusCode());
        $document = \Dom\HTMLDocument::createFromString((string)$response->getBody(), LIBXML_NOERROR);
        $node = $document->querySelector('#canvas-payload');
        self::assertNotNull($node);
        $payload = json_decode(trim((string)$node->textContent), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);

        $config = is_array($payload['config'] ?? null) ? $payload['config'] : [];
        $links = is_array($config['links'] ?? null) ? array_values($config['links']) : [];
        $records = [];
        $zones = is_array($payload['zones'] ?? null) ? $payload['zones'] : [];
        foreach ($zones as $zone) {
            if (!is_array($zone) || !is_array($zone['records'] ?? null)) {
                continue;
            }
            foreach ($zone['records'] as $record) {
                if (is_array($record)) {
                    $typed = [];
                    foreach ($record as $k => $v) {
                        $typed[(string)$k] = $v;
                    }
                    $records[] = $typed;
                }
            }
        }

        return [
            'total' => count($statements),
            'perTable' => QueryLog::selectsPerTable($statements),
            'rowsPerTable' => QueryLog::rowsFetchedPerTable($entries),
            'links' => $links,
            'records' => $records,
        ];
    }
}
