<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Tests\Functional\Filter\Fixtures\QueryLog;

/**
 * Collects the SQL statements executed between start() and stop().
 *
 * Fed by QueryLogMiddleware, a Doctrine driver middleware that a test case
 * registers through $configurationToUseInTestInstance.
 */
final class QueryLog
{
    private static bool $recording = false;

    /** @var list<array{sql: string, rows: int}> */
    private static array $entries = [];

    public static function start(): void
    {
        self::$entries = [];
        self::$recording = true;
    }

    /**
     * @return list<string>
     */
    public static function stop(): array
    {
        $entries = self::stopWithRowCounts();

        return array_map(static fn(array $entry): string => $entry['sql'], $entries);
    }

    /**
     * @return list<array{sql: string, rows: int}>
     */
    public static function stopWithRowCounts(): array
    {
        self::$recording = false;
        $entries = self::$entries;
        self::$entries = [];

        return $entries;
    }

    public static function record(string $sql): ?int
    {
        if (!self::$recording) {
            return null;
        }

        $index = count(self::$entries);
        self::$entries[] = ['sql' => $sql, 'rows' => 0];

        return $index;
    }

    public static function recordFetchedRows(int $entryIndex, int $count): void
    {
        if (self::$recording && $count > 0 && isset(self::$entries[$entryIndex])) {
            self::$entries[$entryIndex]['rows'] += $count;
        }
    }

    /**
     * Number of SELECT statements per table named first in their FROM clause.
     *
     * @param list<string> $statements
     * @return array<string, int>
     */
    public static function selectsPerTable(array $statements): array
    {
        $perTable = [];
        foreach ($statements as $sql) {
            if (preg_match('/^\s*SELECT\b.*?\bFROM\s+[`"]?(\w+)/is', $sql, $matches) !== 1) {
                continue;
            }
            $perTable[$matches[1]] = ($perTable[$matches[1]] ?? 0) + 1;
        }
        arsort($perTable);

        return $perTable;
    }

    /**
     * Total fetched rows across SELECT statements per table named first in their FROM clause.
     *
     * @param list<array{sql: string, rows: int}> $entries
     * @return array<string, int>
     */
    public static function rowsFetchedPerTable(array $entries): array
    {
        $perTable = [];
        foreach ($entries as $entry) {
            if (preg_match('/^\s*SELECT\b.*?\bFROM\s+[`"]?(\w+)/is', $entry['sql'], $matches) !== 1) {
                continue;
            }
            $perTable[$matches[1]] = ($perTable[$matches[1]] ?? 0) + $entry['rows'];
        }
        arsort($perTable);

        return $perTable;
    }
}
