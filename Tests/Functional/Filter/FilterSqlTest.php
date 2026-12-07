<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Tests\Functional\Filter;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Webconsulting\RecordsListTypes\Controller\RecordListController;
use Webconsulting\RecordsListTypes\Service\RecordFilterQueryService;
use Webconsulting\RecordsListTypes\Tests\Functional\Filter\Fixtures\QueryLog\QueryLog;
use Webconsulting\RecordsListTypes\Tests\Functional\Filter\Fixtures\QueryLog\QueryLogMiddleware;

/**
 * H14: the SQL the filters add to the record-list query, as it reaches the
 * database driver. Every value a request can influence must arrive as a
 * bound parameter, never as part of the statement text.
 */
#[CoversClass(RecordFilterQueryService::class)]
final class FilterSqlTest extends AbstractRecordFilterTestCase
{
    private const string MARKER = 'zq7marker';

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
    #[DataProvider('listAndCompact')]
    public function categoryFilterBindsEveryValueOfItsExistsSubSelect(string $viewMode): void
    {
        $first = $this->add('sys_category', 'first', ['title' => 'First']);
        $second = $this->add('sys_category', 'second', ['title' => 'Second']);
        $this->add('tt_content', 'content', ['header' => 'Content', 'CType' => 'text', 'categories' => (string)$second]);

        $statements = $this->statementsOfAListRequest(self::listQuery('tt_content', $viewMode, ['categories' => $first . ',' . $second]));

        $filtered = array_values(array_filter($statements, static fn(string $sql): bool => str_contains($sql, 'EXISTS (SELECT 1 FROM')));
        self::assertNotSame([], $filtered, 'Fixture check: the category filter reached the database.');
        foreach ($filtered as $sql) {
            $normalized = str_replace(['`', '"'], '', $sql);
            self::assertMatchesRegularExpression(
                '/EXISTS \(SELECT 1 FROM sys_category_record_mm record_filter_category_mm WHERE '
                . '\(record_filter_category_mm\.uid_foreign = tt_content\.uid\) AND '
                . '\(record_filter_category_mm\.uid_local IN \((\?|\$\d+), (\?|\$\d+)\)\) AND '
                . '\(record_filter_category_mm\.tablenames = (\?|\$\d+)\) AND '
                . '\(record_filter_category_mm\.fieldname = (\?|\$\d+)\)\)/',
                $normalized,
                'The uid list, the table name and the field name are placeholders.',
            );
        }
    }

    #[Test]
    #[DataProvider('listAndCompact')]
    public function noSubmittedFilterValueBecomesPartOfTheStatementText(string $viewMode): void
    {
        $this->setPageTsConfig(self::STORAGE, "mod.web_list.filters.table.tt_content {\n fields = title,hidden,dateRange,categories,layout\n layout.type = select\n layout.field = header_layout\n}");
        $this->add('sys_category', 'category', ['title' => 'Category']);
        $this->add('tt_content', 'content', ['header' => 'Content', 'CType' => 'text']);

        $statements = $this->statementsOfAListRequest(self::listQuery('tt_content', $viewMode, [
            'title' => self::MARKER . "' OR 1=1 --",
            'hidden' => self::MARKER,
            'layout' => self::MARKER,
            'dateRange' => ['from' => self::MARKER, 'to' => self::MARKER],
            'categories' => '1,' . self::MARKER,
        ]));

        self::assertNotSame([], $statements);
        self::assertSame(
            [],
            array_values(array_filter($statements, static fn(string $sql): bool => str_contains($sql, self::MARKER))),
            'Statements that contain a submitted filter value verbatim.',
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function listAndCompact(): iterable
    {
        yield 'list' => ['list'];
        yield 'compact' => ['compact'];
    }

    /**
     * @param array<string, mixed> $query
     * @return list<string>
     */
    private function statementsOfAListRequest(array $query): array
    {
        $request = $this->createListRequest(self::STORAGE, $query);
        $controller = $this->get(RecordListController::class);
        self::assertInstanceOf(RecordListController::class, $controller);

        QueryLog::start();
        try {
            $controller->mainAction($request);
        } catch (\Doctrine\DBAL\Exception) {
            // PostgreSQL rejects the non-numeric marker for integer columns in the
            // classic List View; the statements up to that point are what matters.
        }

        return QueryLog::stop();
    }
}
