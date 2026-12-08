<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Tests\Functional\Filter;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Webconsulting\RecordsListTypes\Controller\RecordListController;
use Webconsulting\RecordsListTypes\Service\RecordFilterConfigurationService;
use Webconsulting\RecordsListTypes\Service\RecordFilterQueryService;
use Webconsulting\RecordsListTypes\Tests\Functional\Filter\Fixtures\QueryLog\QueryLog;
use Webconsulting\RecordsListTypes\Tests\Functional\Filter\Fixtures\QueryLog\QueryLogMiddleware;

/**
 * Guards the database query cost of filtered and searched record lists in LIVE
 * and in a workspace so N+1 regressions (thumbnail lookups, category option
 * reloads, or per-record workspace loops) are caught without seeding 500 rows
 * across a dozen separate database boots.
 */
#[CoversClass(RecordListController::class)]
#[CoversClass(RecordFilterQueryService::class)]
#[CoversClass(RecordFilterConfigurationService::class)]
final class WorkspaceFilterCostTest extends AbstractRecordFilterTestCase
{
    private const int PAGE_SIZE = 20;
    private const int FEW = 60;
    private const int MANY = 260;

    private const array FILTER = ['table' => 'tt_content', 'displayMode' => 'grid', 'filters' => '1', 'recordFilters' => ['tt_content' => ['title' => 'record']]];
    private const array SEARCH = ['table' => 'tt_content', 'displayMode' => 'grid', 'searchTerm' => 'record'];
    private const array OVERVIEW_SEARCH = ['displayMode' => 'grid', 'searchTerm' => 'record'];

    protected array $configurationToUseInTestInstance = [
        'DB' => [
            'globalDriverMiddlewares' => [
                'records-list-types/query-log' => [
                    'target' => QueryLogMiddleware::class,
                ],
            ],
        ],
    ];

    #[Test]
    public function queryCostScalesWithDisplayedPageSizeInLiveAndWorkspace(): void
    {
        $scenarios = [
            'filter' => self::FILTER,
            'search' => self::SEARCH,
            'search in overview' => self::OVERVIEW_SEARCH,
            'filter and search' => self::FILTER + ['searchTerm' => 'record'],
        ];

        $this->seedContent(self::FEW);
        $fewLiveFilter = $this->measure(self::LIVE, self::FILTER);
        $fewWsUnfiltered = $this->measure(self::WORKSPACE, ['table' => 'tt_content', 'displayMode' => 'grid']);
        $fewWs = [];
        foreach ($scenarios as $name => $query) {
            $fewWs[$name] = $this->measure(self::WORKSPACE, $query);
        }

        $this->seedContent(self::MANY - self::FEW, self::FEW);
        $manyLiveFilter = $this->measure(self::LIVE, self::FILTER);
        $manyWsUnfiltered = $this->measure(self::WORKSPACE, ['table' => 'tt_content', 'displayMode' => 'grid']);

        // 1. LIVE filtered and unfiltered workspace lists stay O(1) as matches grow.
        self::assertSame([self::PAGE_SIZE, self::FEW], [$fewLiveFilter['rows'], $fewLiveFilter['heading']]);
        self::assertSame([self::PAGE_SIZE, self::MANY], [$manyLiveFilter['rows'], $manyLiveFilter['heading']]);
        self::assertEqualsWithDelta($fewLiveFilter['total'], $manyLiveFilter['total'], 3, 'LIVE filtered queries must stay constant.');
        self::assertEqualsWithDelta($fewWsUnfiltered['total'], $manyWsUnfiltered['total'], 3, 'Unfiltered workspace queries must stay constant.');
        self::assertLessThanOrEqual(self::PAGE_SIZE, $manyLiveFilter['perTable']['sys_file_reference'] ?? 0, 'LIVE thumbnail lookups.');

        // 2. Category options load at most once per request in LIVE and workspace.
        $manyWsFilter = $this->measure(self::WORKSPACE, self::FILTER);
        self::assertLessThanOrEqual(1, $manyLiveFilter['categoryOptionQueries']);
        self::assertLessThanOrEqual(1, $manyWsFilter['categoryOptionQueries']);
        self::assertSame(
            $manyLiveFilter['perTable']['sys_category'] ?? 0,
            $manyWsFilter['perTable']['sys_category'] ?? 0,
            'Total sys_category queries must not grow in a workspace.',
        );

        // 3. Filtered/searched workspace views look up thumbnails only for displayed rows
        //    and grow by at most 2 queries per additional matching record.
        foreach ($scenarios as $name => $query) {
            $many = $name === 'filter' ? $manyWsFilter : $this->measure(self::WORKSPACE, $query);
            self::assertSame([self::PAGE_SIZE, self::MANY], [$many['rows'], $many['heading']], $name . ': one page of all matches displayed.');
            self::assertLessThanOrEqual(
                self::PAGE_SIZE,
                $many['perTable']['sys_file_reference'] ?? 0,
                sprintf('%s: thumbnail lookups (%d) must not exceed displayed rows (%d).', $name, $many['perTable']['sys_file_reference'] ?? 0, self::PAGE_SIZE),
            );
            $perRecord = ($many['total'] - $fewWs[$name]['total']) / (self::MANY - self::FEW);
            self::assertLessThanOrEqual(
                2.0,
                $perRecord,
                sprintf('%s: query growth %.2f/record exceeds budget (few=%d, many=%d).', $name, $perRecord, $fewWs[$name]['total'], $many['total']),
            );
        }
    }

    /**
     * @param array<string, mixed> $query
     * @return array{total: int, rows: int, heading: int|null, perTable: array<string, int>, categoryOptionQueries: int}
     */
    private function measure(int $workspace, array $query): array
    {
        $this->switchWorkspace($workspace);
        $request = $this->createListRequest(self::STORAGE, $query);
        $controller = $this->get(RecordListController::class);
        self::assertInstanceOf(RecordListController::class, $controller);

        QueryLog::start();
        $response = $controller->mainAction($request);
        $statements = QueryLog::stop();
        $this->switchWorkspace(self::LIVE);

        $list = new RenderedRecordList((string)$response->getBody());
        $categoryOptionQueries = count(array_filter(
            $statements,
            static fn(string $sql): bool => preg_match('/^\s*SELECT\b.*\btitle\b.*\bFROM\s+[`"]?sys_category\b/is', $sql) === 1,
        ));

        return [
            'total' => count($statements),
            'rows' => count($list->uids('tt_content')),
            'heading' => $list->headingCount('tt_content'),
            'perTable' => QueryLog::selectsPerTable($statements),
            'categoryOptionQueries' => $categoryOptionQueries,
        ];
    }

    private function seedContent(int $number, int $offset = 0): void
    {
        if ($offset === 0) {
            $this->setPageTsConfig(
                self::STORAGE,
                'mod.web_list.viewMode.itemsPerPage = ' . self::PAGE_SIZE . "\nmod.web_list.viewMode.itemsLimitPerTable = " . self::PAGE_SIZE,
            );
            $this->add('sys_category', 'category', ['title' => 'Category']);
        }
        $rows = [];
        foreach (range($offset + 1, $offset + $number) as $index) {
            $rows[] = [self::STORAGE, 'Record ' . $index, 'text', $index * 16];
        }
        $this->connection('tt_content')->bulkInsert('tt_content', $rows, ['pid', 'header', 'CType', 'sorting']);
    }
}
