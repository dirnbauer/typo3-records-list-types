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
    public const int MAX_POSITIONS_PER_REQUEST = 500;
    public const int MIN_COORDINATE = -100_000;
    public const int MAX_COORDINATE = 100_000;
    public const int MAX_SCOPE_LENGTH = 64;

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
        if (trim($rawBody) === '') {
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
     * Validate a page id (non-negative integer).
     */
    public function validatePageId(mixed $value): ?int
    {
        if (!is_int($value) || $value < 0) {
            return null;
        }

        return $value;
    }

    /**
     * Validate a layout scope: `*` or the name of an existing TCA table.
     */
    public function validateScope(mixed $value): ?string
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

        return $this->tcaSchemaFactory->has($value) ? $value : null;
    }

    /**
     * Validate submitted card positions for a given validated scope.
     *
     * Rejects the entire map on the first invalid entry.
     *
     * @return array{
     *     valid: true,
     *     positions: array<string, array{0: int, 1: int}>,
     * }|array{
     *     valid: false,
     *     reason: self::REASON_TOO_MANY_POSITIONS|self::REASON_INVALID_POSITIONS,
     * }
     */
    public function validatePositions(mixed $rawPositions, string $scope): array
    {
        if (!$rawPositions instanceof \stdClass) {
            return ['valid' => false, 'reason' => self::REASON_INVALID_POSITIONS];
        }

        $entries = get_object_vars($rawPositions);
        if (count($entries) > self::MAX_POSITIONS_PER_REQUEST) {
            return ['valid' => false, 'reason' => self::REASON_TOO_MANY_POSITIONS];
        }

        $validated = [];
        foreach ($entries as $key => $value) {
            if (!is_string($key) || preg_match('/\A([a-z0-9_]+):(\d+)\z/', $key, $matches) !== 1) {
                return ['valid' => false, 'reason' => self::REASON_INVALID_POSITIONS];
            }

            $tableName = $matches[1];
            if (!$this->tcaSchemaFactory->has($tableName)) {
                return ['valid' => false, 'reason' => self::REASON_INVALID_POSITIONS];
            }

            if ($scope !== '*' && $tableName !== $scope) {
                return ['valid' => false, 'reason' => self::REASON_INVALID_POSITIONS];
            }

            if (!is_array($value) || !array_is_list($value) || count($value) !== 2) {
                return ['valid' => false, 'reason' => self::REASON_INVALID_POSITIONS];
            }

            $x = $value[0];
            $y = $value[1];
            if (!is_int($x) || !is_int($y)) {
                return ['valid' => false, 'reason' => self::REASON_INVALID_POSITIONS];
            }

            if (
                $x < self::MIN_COORDINATE
                || $x > self::MAX_COORDINATE
                || $y < self::MIN_COORDINATE
                || $y > self::MAX_COORDINATE
            ) {
                return ['valid' => false, 'reason' => self::REASON_INVALID_POSITIONS];
            }

            $validated[$key] = [$x, $y];
        }

        return [
            'valid' => true,
            'positions' => $validated,
        ];
    }
}
