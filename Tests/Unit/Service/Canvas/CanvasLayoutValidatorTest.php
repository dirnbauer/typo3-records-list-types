<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Tests\Unit\Service\Canvas;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TYPO3\CMS\Core\Schema\TcaSchemaFactory;
use Webconsulting\RecordsListTypes\Service\Canvas\CanvasLayoutRepository;
use Webconsulting\RecordsListTypes\Service\Canvas\CanvasLayoutValidator;

final class CanvasLayoutValidatorTest extends TestCase
{
    #[Test]
    #[DataProvider('jsonObjectProvider')]
    public function decodeJsonObjectAcceptsObjectsOnly(string $rawBody, bool $expectedValid): void
    {
        $validator = $this->createValidator([]);
        $decoded = $validator->decodeJsonObject($rawBody);

        if ($expectedValid) {
            self::assertInstanceOf(\stdClass::class, $decoded);
        } else {
            self::assertNull($decoded);
        }
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function jsonObjectProvider(): iterable
    {
        yield 'valid json object' => ['{"pageId":1,"scope":"*"}', true];
        yield 'empty json object' => ['{}', true];
        yield 'empty body' => ['', false];
        yield 'whitespace body' => ['   ', false];
        yield 'malformed json' => ['{"pageId":', false];
        yield 'json array' => ['[1,2,3]', false];
        yield 'json null' => ['null', false];
        yield 'json string' => ['"hello"', false];
        yield 'json number' => ['42', false];
        yield 'json boolean' => ['true', false];
        yield 'oversized body' => ['{"pad":"' . str_repeat('a', 66_000) . '"}', false];
    }

    #[Test]
    #[DataProvider('pageIdProvider')]
    public function validatePageIdAcceptsNonNegativeIntegersOnly(mixed $input, ?int $expected): void
    {
        $validator = $this->createValidator([]);

        self::assertSame($expected, $validator->validatePageId($input));
    }

    /**
     * @return iterable<string, array{mixed, ?int}>
     */
    public static function pageIdProvider(): iterable
    {
        yield 'zero' => [0, 0];
        yield 'positive int' => [42, 42];
        yield 'max 32-bit int' => [2_147_483_647, 2_147_483_647];
        yield 'above max 32-bit int' => [2_147_483_648, null];
        yield 'negative int' => [-1, null];
        yield 'numeric string' => ['42', null];
        yield 'float' => [42.0, null];
        yield 'boolean' => [true, null];
        yield 'null' => [null, null];
    }

    #[Test]
    #[DataProvider('scopeProvider')]
    public function validateScopeAcceptsWildcardAndExistingTcaTablesOnly(mixed $input, ?string $expected): void
    {
        $validator = $this->createValidator(['tt_content', 'sys_category']);

        self::assertSame($expected, $validator->validateScope($input));
    }

    /**
     * @return iterable<string, array{mixed, ?string}>
     */
    public static function scopeProvider(): iterable
    {
        yield 'wildcard' => ['*', '*'];
        yield 'existing table' => ['tt_content', 'tt_content'];
        yield 'unknown table' => ['tx_missing_table', null];
        yield 'empty string' => ['', null];
        yield 'uppercase table' => ['TT_CONTENT', null];
        yield 'trailing newline' => ["tt_content\n", null];
        yield 'sql injection attempt' => ['tt_content; DROP TABLE pages', null];
        yield 'exceeds 64 chars' => [str_repeat('a', 65), null];
        yield 'non-string' => [123, null];
    }

    #[Test]
    public function validatePositionsAcceptsValidMapsBoundariesAndMaxBatchSize(): void
    {
        $validator = $this->createValidator(['tt_content', 'sys_category']);

        $emptyResult = $validator->validatePositions(new \stdClass(), '*');
        self::assertTrue($emptyResult['valid']);
        self::assertSame([], $emptyResult['positions']);

        $boundaryInput = (object)[
            'tt_content:1' => [-100_000, 100_000],
            'sys_category:2147483647' => [100_000, -100_000],
        ];
        $boundaryResult = $validator->validatePositions($boundaryInput, '*');
        self::assertTrue($boundaryResult['valid']);
        self::assertSame([
            'tt_content:1' => [-100_000, 100_000],
            'sys_category:2147483647' => [100_000, -100_000],
        ], $boundaryResult['positions']);

        $maxBatch = [];
        for ($i = 1; $i <= CanvasLayoutValidator::MAX_POSITIONS_PER_REQUEST; $i++) {
            $maxBatch['tt_content:' . $i] = [$i, -$i];
        }
        $batchResult = $validator->validatePositions((object)$maxBatch, 'tt_content');
        self::assertTrue($batchResult['valid']);
        self::assertCount(CanvasLayoutValidator::MAX_POSITIONS_PER_REQUEST, $batchResult['positions']);
    }

    #[Test]
    #[DataProvider('invalidPositionsProvider')]
    public function validatePositionsRejectsInvalidEntries(mixed $input, string $scope, string $expectedReason): void
    {
        $validator = $this->createValidator(['tt_content', 'sys_category']);

        $result = $validator->validatePositions($input, $scope);

        self::assertFalse($result['valid']);
        self::assertSame($expectedReason, $result['reason']);
    }

    /**
     * @return iterable<string, array{mixed, string, string}>
     */
    public static function invalidPositionsProvider(): iterable
    {
        yield 'json array instead of object' => [[], '*', CanvasLayoutValidator::REASON_INVALID_POSITIONS];
        yield 'null instead of object' => [null, '*', CanvasLayoutValidator::REASON_INVALID_POSITIONS];
        yield 'string instead of object' => ['{}', '*', CanvasLayoutValidator::REASON_INVALID_POSITIONS];
        yield 'malformed key without uid' => [(object)['tt_content' => [0, 0]], '*', CanvasLayoutValidator::REASON_INVALID_POSITIONS];
        yield 'malformed key non-numeric uid' => [(object)['tt_content:abc' => [0, 0]], '*', CanvasLayoutValidator::REASON_INVALID_POSITIONS];
        yield 'malformed key negative uid' => [(object)['tt_content:-1' => [0, 0]], '*', CanvasLayoutValidator::REASON_INVALID_POSITIONS];
        yield 'zero uid' => [(object)['tt_content:0' => [0, 0]], '*', CanvasLayoutValidator::REASON_INVALID_POSITIONS];
        yield 'leading zero uid' => [(object)['tt_content:01' => [0, 0]], '*', CanvasLayoutValidator::REASON_INVALID_POSITIONS];
        yield 'uid above 32-bit max' => [(object)['tt_content:2147483648' => [0, 0]], '*', CanvasLayoutValidator::REASON_INVALID_POSITIONS];
        yield 'arbitrarily long uid' => [(object)['tt_content:' . str_repeat('9', 100) => [0, 0]], '*', CanvasLayoutValidator::REASON_INVALID_POSITIONS];
        yield 'table name exceeding 64 chars' => [(object)[str_repeat('a', 65) . ':1' => [0, 0]], '*', CanvasLayoutValidator::REASON_INVALID_POSITIONS];
        yield 'malformed key uppercase table' => [(object)['TT_CONTENT:1' => [0, 0]], '*', CanvasLayoutValidator::REASON_INVALID_POSITIONS];
        yield 'malformed key trailing newline' => [(object)["tt_content:1\n" => [0, 0]], '*', CanvasLayoutValidator::REASON_INVALID_POSITIONS];
        yield 'malformed numeric key' => [(object)['0' => [0, 0]], '*', CanvasLayoutValidator::REASON_INVALID_POSITIONS];
        yield 'unknown tca table in key' => [(object)['tx_missing_table:1' => [0, 0]], '*', CanvasLayoutValidator::REASON_INVALID_POSITIONS];
        yield 'key of another table in table scope' => [(object)['sys_category:1' => [0, 0]], 'tt_content', CanvasLayoutValidator::REASON_INVALID_POSITIONS];
        yield 'associative object coordinate' => [(object)['tt_content:1' => (object)['0' => 10, '1' => 20]], '*', CanvasLayoutValidator::REASON_INVALID_POSITIONS];
        yield 'single coordinate' => [(object)['tt_content:1' => [10]], '*', CanvasLayoutValidator::REASON_INVALID_POSITIONS];
        yield 'three coordinates' => [(object)['tt_content:1' => [10, 20, 30]], '*', CanvasLayoutValidator::REASON_INVALID_POSITIONS];
        yield 'float x coordinate' => [(object)['tt_content:1' => [10.5, 20]], '*', CanvasLayoutValidator::REASON_INVALID_POSITIONS];
        yield 'float whole number coordinate' => [(object)['tt_content:1' => [10.0, 20]], '*', CanvasLayoutValidator::REASON_INVALID_POSITIONS];
        yield 'string coordinate' => [(object)['tt_content:1' => ['10', 20]], '*', CanvasLayoutValidator::REASON_INVALID_POSITIONS];
        yield 'boolean coordinate' => [(object)['tt_content:1' => [true, 20]], '*', CanvasLayoutValidator::REASON_INVALID_POSITIONS];
        yield 'x above upper bound' => [(object)['tt_content:1' => [100_001, 0]], '*', CanvasLayoutValidator::REASON_INVALID_POSITIONS];
        yield 'x below lower bound' => [(object)['tt_content:1' => [-100_001, 0]], '*', CanvasLayoutValidator::REASON_INVALID_POSITIONS];
        yield 'y above upper bound' => [(object)['tt_content:1' => [0, 100_001]], '*', CanvasLayoutValidator::REASON_INVALID_POSITIONS];
        yield 'y below lower bound' => [(object)['tt_content:1' => [0, -100_001]], '*', CanvasLayoutValidator::REASON_INVALID_POSITIONS];
        yield 'valid entry followed by invalid entry rejects whole map' => [
            (object)['tt_content:1' => [10, 20], 'tt_content:2' => [10, 'bad']],
            '*',
            CanvasLayoutValidator::REASON_INVALID_POSITIONS,
        ];
    }

    #[Test]
    public function validatePositionsRejectsMoreThanFiveHundredEntries(): void
    {
        $validator = $this->createValidator(['tt_content']);
        $entries = [];
        for ($i = 1; $i <= CanvasLayoutValidator::MAX_POSITIONS_PER_REQUEST + 1; $i++) {
            $entries['tt_content:' . $i] = [$i, $i];
        }

        $result = $validator->validatePositions((object)$entries, '*');

        self::assertFalse($result['valid']);
        self::assertSame(CanvasLayoutValidator::REASON_TOO_MANY_POSITIONS, $result['reason']);
    }

    #[Test]
    public function validatePositionsTreatsUnreadableAndUnknownTablesIdenticallyWithCallback(): void
    {
        $validator = $this->createValidator(['tt_content', 'fe_users']);
        $isTableAllowed = static fn(string $table): bool => $table === 'tt_content';

        $unknownResult = $validator->validatePositions((object)['tx_missing:1' => [10, 20]], '*', $isTableAllowed);
        $unreadableResult = $validator->validatePositions((object)['fe_users:1' => [10, 20]], '*', $isTableAllowed);

        self::assertSame(['valid' => false, 'reason' => CanvasLayoutValidator::REASON_INVALID_POSITIONS], $unknownResult);
        self::assertSame($unknownResult, $unreadableResult);

        $allowedResult = $validator->validatePositions((object)['tt_content:1' => [10, 20]], '*', $isTableAllowed);
        self::assertTrue($allowedResult['valid']);
        self::assertSame(['tt_content:1' => [10, 20]], $allowedResult['positions']);
    }

    #[Test]
    public function mergePositionsOverwritesSubmittedRefreshesRecencyAndEvictsOldestAtCap(): void
    {
        $existing = [];
        for ($i = 1; $i <= CanvasLayoutRepository::MAX_STORED_POSITIONS; $i++) {
            $existing['tt_content:' . $i] = [$i, 0];
        }

        // Update the very oldest entry (tt_content:1) and add 3 new entries.
        $merged = CanvasLayoutRepository::mergePositions($existing, [
            'tt_content:1' => [999, 888],
            'tt_content:2001' => [1, 1],
            'tt_content:2002' => [2, 2],
            'tt_content:2003' => [3, 3],
        ]);

        self::assertCount(CanvasLayoutRepository::MAX_STORED_POSITIONS, $merged);
        // tt_content:1 was refreshed and must survive; tt_content:2..4 (oldest untouched) are evicted.
        self::assertSame([999, 888], $merged['tt_content:1'] ?? null);
        self::assertArrayNotHasKey('tt_content:2', $merged);
        self::assertArrayNotHasKey('tt_content:3', $merged);
        self::assertArrayNotHasKey('tt_content:4', $merged);
        self::assertSame([5, 0], $merged['tt_content:5'] ?? null);
        self::assertSame([3, 3], $merged['tt_content:2003'] ?? null);
    }

    /**
     * @param list<string> $tables
     */
    private function createValidator(array $tables): CanvasLayoutValidator
    {
        $tcaSchemaFactory = self::createStub(TcaSchemaFactory::class);
        $tcaSchemaFactory->method('has')
            ->willReturnCallback(static fn(string $table): bool => in_array($table, $tables, true));

        return new CanvasLayoutValidator($tcaSchemaFactory);
    }
}
