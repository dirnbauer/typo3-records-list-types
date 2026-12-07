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

    /** @var list<string> */
    private static array $statements = [];

    public static function start(): void
    {
        self::$statements = [];
        self::$recording = true;
    }

    /**
     * @return list<string>
     */
    public static function stop(): array
    {
        self::$recording = false;
        $statements = self::$statements;
        self::$statements = [];

        return $statements;
    }

    public static function record(string $sql): void
    {
        if (self::$recording) {
            self::$statements[] = $sql;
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
}
