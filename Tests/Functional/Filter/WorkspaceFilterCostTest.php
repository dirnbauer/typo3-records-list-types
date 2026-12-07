<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Tests\Functional\Filter;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Webconsulting\RecordsListTypes\Controller\RecordListController;
use Webconsulting\RecordsListTypes\Service\RecordFilterConfigurationService;
use Webconsulting\RecordsListTypes\Service\RecordFilterQueryService;
use Webconsulting\RecordsListTypes\Tests\Functional\Filter\Fixtures\QueryLog\QueryLog;
use Webconsulting\RecordsListTypes\Tests\Functional\Filter\Fixtures\QueryLog\QueryLogMiddleware;

/**
 * H12: what a filtered or searched list costs in database queries.
 *
 * The page holds 100 and then 500 content elements that all match, without
 * any workspace version; the Grid view shows 20 per page. tt_content has a
 * thumbnail field configured (gridView.table.tt_content.imageField = image),
 * so building the view data of a record costs one sys_file_reference lookup.
 *
 * Numbers measured on SQLite with TYPO3 14.3.12 for one page view (100 / 500
 * matching records):
 *
 *   LIVE, filter                               65 /    64 queries
 *   workspace, no filter or search             81 /    82
 *   workspace, filter                       1 231 / 6 030   (12 per record)
 *   workspace, search                         625 / 3 024   ( 6 per record)
 *   workspace, search in the table overview   958 / 4 557   ( 9 per record)
 *   workspace, filter and search            1 632 / 8 031   (16 per record)
 */
#[CoversClass(RecordListController::class)]
#[CoversClass(RecordFilterQueryService::class)]
#[CoversClass(RecordFilterConfigurationService::class)]
final class WorkspaceFilterCostTest extends AbstractRecordFilterTestCase
{
    private const int PAGE_SIZE = 20;
    private const int FEW = 100;
    private const int MANY = 500;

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

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function workspaceScenarios(): iterable
    {
        yield 'filter' => [self::FILTER];
        yield 'search' => [self::SEARCH];
        yield 'search in the table overview' => [self::OVERVIEW_SEARCH];
        yield 'filter and search' => [self::FILTER + ['searchTerm' => 'record']];
    }

    #[Test]
    public function costOfAFilteredLiveListDoesNotDependOnTheNumberOfMatches(): void
    {
        $this->seedContent(self::FEW);
        $few = $this->measure(self::LIVE, self::FILTER);
        $this->seedContent(self::MANY - self::FEW, self::FEW);
        $many = $this->measure(self::LIVE, self::FILTER);

        self::assertSame([self::PAGE_SIZE, self::FEW], [$few['rows'], $few['heading']]);
        self::assertSame([self::PAGE_SIZE, self::MANY], [$many['rows'], $many['heading']]);
        self::assertEqualsWithDelta($few['total'], $many['total'], 3, 'Queries for 100 and for 500 matching records.');
        self::assertLessThanOrEqual(self::PAGE_SIZE, $many['perTable']['sys_file_reference'] ?? 0, 'Thumbnail lookups.');
    }

    #[Test]
    public function costOfAnUnfilteredWorkspaceListDoesNotDependOnTheNumberOfRecords(): void
    {
        $this->seedContent(self::FEW);
        $few = $this->measure(self::WORKSPACE, ['table' => 'tt_content', 'displayMode' => 'grid']);
        $this->seedContent(self::MANY - self::FEW, self::FEW);
        $many = $this->measure(self::WORKSPACE, ['table' => 'tt_content', 'displayMode' => 'grid']);

        self::assertEqualsWithDelta($few['total'], $many['total'], 3, 'Queries for 100 and for 500 records.');
    }

    /**
     * @param array<string, mixed> $query
     */
    #[Test]
    #[DataProvider('workspaceScenarios')]
    public function workspaceListLooksUpThumbnailsForTheDisplayedRecordsOnly(array $query): void
    {
        $this->seedContent(self::MANY);

        $result = $this->measure(self::WORKSPACE, $query);

        self::assertSame(self::PAGE_SIZE, $result['rows'], 'Fixture check: one page of records is displayed.');
        self::assertLessThanOrEqual(
            self::PAGE_SIZE,
            $result['perTable']['sys_file_reference'] ?? 0,
            sprintf(
                '%d records are displayed, %d match. Thumbnail lookups (sys_file_reference queries): %d.',
                $result['rows'],
                self::MANY,
                $result['perTable']['sys_file_reference'] ?? 0,
            ),
        );
    }

    /**
     * Category options are loaded at most once per request via
     * RecordFilterConfigurationService (cached per request). TYPO3 core's
     * PageLanguageInformationService::getOrphanedLanguageIds() also runs one
     * language-check SELECT on sys_category per uncached request, so we count
     * category-option queries (selecting title) directly as well as asserting
     * workspace matches LIVE.
     */
    #[Test]
    public function workspaceFilterLoadsTheCategoryOptionsOncePerRequest(): void
    {
        $this->seedContent(self::MANY);

        $live = $this->measure(self::LIVE, self::FILTER);
        $workspace = $this->measure(self::WORKSPACE, self::FILTER);

        self::assertLessThanOrEqual(
            1,
            $live['categoryOptionQueries'],
            sprintf('Category-option queries in LIVE: %d.', $live['categoryOptionQueries']),
        );
        self::assertLessThanOrEqual(
            1,
            $workspace['categoryOptionQueries'],
            sprintf(
                'Category-option queries for one filtered page view: %d in LIVE, %d in the workspace (%d matching records).',
                $live['categoryOptionQueries'],
                $workspace['categoryOptionQueries'],
                self::MANY,
            ),
        );
        self::assertSame(
            $live['perTable']['sys_category'] ?? 0,
            $workspace['perTable']['sys_category'] ?? 0,
            'Total sys_category queries must not grow in a workspace.',
        );
    }

    /**
     * @param array<string, mixed> $query
     */
    #[Test]
    #[DataProvider('workspaceScenarios')]
    public function costOfAWorkspaceListGrowsByAtMostTwoQueriesPerMatchingRecord(array $query): void
    {
        $this->seedContent(self::FEW);
        $few = $this->measure(self::WORKSPACE, $query);
        $this->seedContent(self::MANY - self::FEW, self::FEW);
        $many = $this->measure(self::WORKSPACE, $query);
        $perRecord = ($many['total'] - $few['total']) / (self::MANY - self::FEW);

        self::assertSame([self::PAGE_SIZE, self::MANY], [$many['rows'], $many['heading']], 'Fixture check: one page of all matches is displayed.');
        self::assertLessThanOrEqual(
            2.0,
            $perRecord,
            sprintf(
                'Queries for one page view: %d with %d matches, %d with %d matches, i.e. %.1f per additional record. Per table for %d matches: %s.',
                $few['total'],
                self::FEW,
                $many['total'],
                self::MANY,
                $perRecord,
                self::MANY,
                json_encode(array_slice($many['perTable'], 0, 4, true), JSON_THROW_ON_ERROR),
            ),
        );
    }

    // ------------------------------------------------------------------
    // Fixtures and helpers
    // ------------------------------------------------------------------

    /**
     * Renders one page view and returns what it cost.
     *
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

    /**
     * Adds plain live content elements "Record n". They carry no workspace
     * fields, relations or files, so a bulk insert stores exactly what
     * DataHandler would store for them.
     */
    private function seedContent(int $number, int $offset = 0): void
    {
        if ($offset === 0) {
            $this->setPageTsConfig(
                self::STORAGE,
                'mod.web_list.viewMode.itemsPerPage = ' . self::PAGE_SIZE . "\nmod.web_list.viewMode.itemsLimitPerTable = " . self::PAGE_SIZE,
            );
            // One category, so that tt_content offers its category filter like on a real site.
            $this->add('sys_category', 'category', ['title' => 'Category']);
        }
        $rows = [];
        foreach (range($offset + 1, $offset + $number) as $index) {
            $rows[] = [self::STORAGE, 'Record ' . $index, 'text', $index * 16];
        }
        $this->connection('tt_content')->bulkInsert('tt_content', $rows, ['pid', 'header', 'CType', 'sorting']);
    }
}
