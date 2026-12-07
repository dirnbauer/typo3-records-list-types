<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Service\Canvas;

use TYPO3\CMS\Core\Schema\TcaSchemaFactory;
use TYPO3\CMS\Core\SingletonInterface;

/**
 * Validates JSON payloads, scopes and card positions submitted to the Canvas
 * arrangement AJAX endpoints.
 */
final readonly class CanvasLayoutValidator implements SingletonInterface
{
    public const int MAX_REQUEST_BODY_BYTES = 65_536;
    public const int MAX_POSITIONS_PER_REQUEST = 500;
    public const int MIN_COORDINATE = -100_000;
    public const int MAX_COORDINATE = 100_000;
    public const int MAX_SCOPE_LENGTH = 64;
    public const int MAX_UID = 2_147_483_647;

    public const string REASON_TOO_MANY_POSITIONS = 'too_many_positions';
    public const string REASON_INVALID_POSITIONS = 'invalid_positions';

    public function __construct(
        private TcaSchemaFactory $tcaSchemaFactory,
    ) {}

    /**
     * Decode a JSON request body into a top-level JSON object.
     */
    public function decodeJsonObject(string $rawBody): ?\stdClass
    {
        if (strlen($rawBody) > self::MAX_REQUEST_BODY_BYTES || trim($rawBody) === '') {
            return null;
        }

        try {
            $decoded = json_decode($rawBody, false, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        return $decoded instanceof \stdClass ? $decoded : null;
    }

    /**
     * Validate a page id (non-negative integer within TYPO3 uid range).
     */
    public function validatePageId(mixed $value): ?int
    {
        if (!is_int($value) || $value < 0 || $value > self::MAX_UID) {
            return null;
        }

        return $value;
    }

    /**
     * Parse a canonical `<table>:<uid>` card key (lowercase table identifier up
     * to 64 bytes and canonical positive uid in `1..MAX_UID`, no leading zeros).
     *
     * @return array{table: string, uid: int}|null
     */
    public static function parseCardId(string $cardId): ?array
    {
        if (preg_match('/\A([a-z0-9_]+):([1-9][0-9]{0,9})\z/', $cardId, $matches) !== 1) {
            return null;
        }

        $tableName = $matches[1];
        if (strlen($tableName) > self::MAX_SCOPE_LENGTH) {
            return null;
        }

        $uid = (int)$matches[2];
        if ($uid < 1 || $uid > self::MAX_UID) {
            return null;
        }

        return [
            'table' => $tableName,
            'uid' => $uid,
        ];
    }

    /**
     * Validate a `[x, y]` integer coordinate pair within allowed canvas bounds.
     *
     * @return array{0: int, 1: int}|null
     */
    public static function extractValidCoordinates(mixed $value): ?array
    {
        if (!is_array($value) || !array_is_list($value) || count($value) !== 2) {
            return null;
        }

        $x = $value[0];
        $y = $value[1];
        if (!is_int($x) || !is_int($y)) {
            return null;
        }

        if (
            $x < self::MIN_COORDINATE
            || $x > self::MAX_COORDINATE
            || $y < self::MIN_COORDINATE
            || $y > self::MAX_COORDINATE
        ) {
            return null;
        }

        return [$x, $y];
    }

    /**
     * Validate the syntax of a layout scope without inspecting TCA table existence:
     * `*` or a lowercase identifier up to `MAX_SCOPE_LENGTH` bytes.
     */
    public function validateScopeSyntax(mixed $value): ?string
    {
        if (!is_string($value) || $value === '') {
            return null;
        }

        if ($value === '*') {
            return '*';
        }

        if (strlen($value) > self::MAX_SCOPE_LENGTH) {
            return null;
        }

        if (preg_match('/\A[a-z0-9_]+\z/', $value) !== 1) {
            return null;
        }

        return $value;
    }

    /**
     * Validate a layout scope: `*` or the name of an existing (and optionally
     * caller-permitted) TCA table.
     *
     * @param (\Closure(string): bool)|null $isTableAllowed
     */
    public function validateScope(mixed $value, ?\Closure $isTableAllowed = null): ?string
    {
        $scope = $this->validateScopeSyntax($value);
        if ($scope === null || $scope === '*') {
            return $scope;
        }

        $allowed = $isTableAllowed !== null
            ? $isTableAllowed($scope)
            : $this->tcaSchemaFactory->has($scope);

        return $allowed ? $scope : null;
    }

    /**
     * Validate submitted card positions for a given validated scope.
     *
     * Rejects the entire map on the first invalid entry. When `$isTableAllowed`
     * is provided, every card key's table must satisfy it (treating unknown and
     * unreadable tables identically).
     *
     * @param (\Closure(string): bool)|null $isTableAllowed
     * @return array{
     *     valid: true,
     *     positions: array<string, array{0: int, 1: int}>,
     * }|array{
     *     valid: false,
     *     reason: self::REASON_TOO_MANY_POSITIONS|self::REASON_INVALID_POSITIONS,
     * }
     */
    public function validatePositions(
        mixed $rawPositions,
        string $scope,
        ?\Closure $isTableAllowed = null,
    ): array {
        if (!$rawPositions instanceof \stdClass) {
            return ['valid' => false, 'reason' => self::REASON_INVALID_POSITIONS];
        }

        $entries = get_object_vars($rawPositions);
        if (count($entries) > self::MAX_POSITIONS_PER_REQUEST) {
            return ['valid' => false, 'reason' => self::REASON_TOO_MANY_POSITIONS];
        }

        $validated = [];
        foreach ($entries as $key => $value) {
            if (!is_string($key)) {
                return ['valid' => false, 'reason' => self::REASON_INVALID_POSITIONS];
            }

            $parsedKey = self::parseCardId($key);
            if ($parsedKey === null) {
                return ['valid' => false, 'reason' => self::REASON_INVALID_POSITIONS];
            }

            $tableName = $parsedKey['table'];
            $tableAllowed = $isTableAllowed !== null
                ? $isTableAllowed($tableName)
                : $this->tcaSchemaFactory->has($tableName);
            if (!$tableAllowed) {
                return ['valid' => false, 'reason' => self::REASON_INVALID_POSITIONS];
            }

            if ($scope !== '*' && $tableName !== $scope) {
                return ['valid' => false, 'reason' => self::REASON_INVALID_POSITIONS];
            }

            $coordinates = self::extractValidCoordinates($value);
            if ($coordinates === null) {
                return ['valid' => false, 'reason' => self::REASON_INVALID_POSITIONS];
            }

            $validated[$key] = $coordinates;
        }

        return [
            'valid' => true,
            'positions' => $validated,
        ];
    }
}
