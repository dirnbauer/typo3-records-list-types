<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Service\Canvas;

use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\SingletonInterface;

/**
 * Persists per-user, per-page, per-scope Canvas card arrangements in
 * `tx_recordslisttypes_canvas_layout`.
 *
 * When the database table has not been created yet (schema not updated), every
 * operation degrades cleanly without throwing so the Records module keeps
 * rendering.
 */
final readonly class CanvasLayoutRepository implements SingletonInterface
{
    public const string TABLE_NAME = 'tx_recordslisttypes_canvas_layout';
    public const int MAX_STORED_POSITIONS = 2000;
    /**
     * Exact compact JSON size for 2 000 maximal valid entries
     * (`"<64-char table>:<10-digit uid>":[-100000,-100000]` = 95 bytes each,
     * plus 1 999 commas and 2 outer braces = 192 001 bytes), rounded up to
     * 256 KiB so valid rows always fit while oversized rows are refused
     * before `json_decode()`.
     */
    public const int MAX_STORED_JSON_BYTES = 262_144;
    private const int MAX_TRANSACTION_ATTEMPTS = 8;
    private const int RETRY_BASE_DELAY_MICROS = 25_000;

    public function __construct(
        private ConnectionPool $connectionPool,
        private Context $context,
    ) {}

    /**
     * Check whether the layout storage table exists in the database.
     */
    public function tableExists(): bool
    {
        return $this->getConnection()->createSchemaManager()->tablesExist([self::TABLE_NAME]);
    }

    /**
     * Load the stored arrangement for a backend user, page and scope in a single query.
     *
     * Returns `persistent: false` if the table has not been created yet.
     *
     * @return array{
     *     persistent: bool,
     *     hasSavedLayout: bool,
     *     positions: array<string, array{0: int, 1: int}>,
     * }
     */
    public function load(int $backendUserId, int $pageId, string $scope): array
    {
        $queryBuilder = $this->getConnection()->createQueryBuilder();
        $queryBuilder->getRestrictions()->removeAll();

        try {
            $row = $queryBuilder
                ->select('layout')
                ->from(self::TABLE_NAME)
                ->where(
                    $queryBuilder->expr()->eq(
                        'be_user',
                        $queryBuilder->createNamedParameter($backendUserId, ParameterType::INTEGER),
                    ),
                    $queryBuilder->expr()->eq(
                        'page_uid',
                        $queryBuilder->createNamedParameter($pageId, ParameterType::INTEGER),
                    ),
                    $queryBuilder->expr()->eq(
                        'scope',
                        $queryBuilder->createNamedParameter($scope, ParameterType::STRING),
                    ),
                )
                ->setMaxResults(1)
                ->executeQuery()
                ->fetchAssociative();
        } catch (TableNotFoundException) {
            return [
                'persistent' => false,
                'hasSavedLayout' => false,
                'positions' => [],
            ];
        }

        if ($row === false) {
            return [
                'persistent' => true,
                'hasSavedLayout' => false,
                'positions' => [],
            ];
        }

        return [
            'persistent' => true,
            'hasSavedLayout' => true,
            'positions' => $this->decodePositions($row['layout'] ?? null),
        ];
    }

    /**
     * Merge submitted positions into the stored arrangement inside one transaction.
     *
     * Submitted entries overwrite stored entries for the same card id and keep
     * untouched stored entries. At most `MAX_STORED_POSITIONS` (2 000) entries
     * are kept; when the cap is exceeded, the oldest untouched entries are
     * evicted first.
     *
     * Returns `false` if the storage table does not exist yet.
     *
     * @param array<string, array{0: int, 1: int}> $submittedPositions
     */
    public function mergeSave(int $backendUserId, int $pageId, string $scope, array $submittedPositions): bool
    {
        $connection = $this->getConnection();

        for ($attempt = 1; $attempt <= self::MAX_TRANSACTION_ATTEMPTS; $attempt++) {
            try {
                $this->runMergeSaveTransaction($connection, $backendUserId, $pageId, $scope, $submittedPositions);

                return true;
            } catch (TableNotFoundException) {
                return false;
            } catch (UniqueConstraintViolationException|RetryableException $exception) {
                if ($attempt >= self::MAX_TRANSACTION_ATTEMPTS) {
                    throw $exception;
                }
                usleep(self::RETRY_BASE_DELAY_MICROS * $attempt);
            } catch (DriverException $exception) {
                if (!$this->isRetryableSqliteLockException($connection, $exception) || $attempt >= self::MAX_TRANSACTION_ATTEMPTS) {
                    throw $exception;
                }
                usleep(self::RETRY_BASE_DELAY_MICROS * $attempt);
            }
        }

        return true;
    }

    /**
     * @param array<string, array{0: int, 1: int}> $submittedPositions
     */
    private function runMergeSaveTransaction(
        Connection $connection,
        int $backendUserId,
        int $pageId,
        string $scope,
        array $submittedPositions,
    ): void {
        if ($connection->getDatabasePlatform() instanceof SQLitePlatform && $connection->getTransactionNestingLevel() === 0) {
            // Acquire the RESERVED write lock before reading so concurrent SQLite
            // saves do not deadlock upgrading SHARED locks to RESERVED.
            $connection->executeStatement('BEGIN IMMEDIATE');
            try {
                $this->executeMergeSave($connection, $backendUserId, $pageId, $scope, $submittedPositions);
                $connection->executeStatement('COMMIT');
            } catch (\Throwable $exception) {
                try {
                    $connection->executeStatement('ROLLBACK');
                } catch (\Throwable) {
                    // SQLite may already have rolled back automatically on error.
                }

                throw $exception;
            }

            return;
        }

        $connection->transactional(function (Connection $txConnection) use (
            $backendUserId,
            $pageId,
            $scope,
            $submittedPositions,
        ): void {
            $this->executeMergeSave($txConnection, $backendUserId, $pageId, $scope, $submittedPositions);
        });
    }

    /**
     * @param array<string, array{0: int, 1: int}> $submittedPositions
     */
    private function executeMergeSave(
        Connection $txConnection,
        int $backendUserId,
        int $pageId,
        string $scope,
        array $submittedPositions,
    ): void {
        $existingRow = $this->fetchRowForUpdate($txConnection, $backendUserId, $pageId, $scope);
        $existingPositions = $existingRow !== null
            ? $this->decodePositions($existingRow['layout'] ?? null)
            : [];

        $merged = self::mergePositions($existingPositions, $submittedPositions);
        $encoded = $merged === [] ? '{}' : json_encode($merged, JSON_THROW_ON_ERROR);
        $now = $this->getCurrentTimestamp();

        if ($existingRow !== null) {
            $rowUid = is_numeric($existingRow['uid'] ?? null) ? (int)$existingRow['uid'] : 0;
            $updateBuilder = $txConnection->createQueryBuilder();
            $updateBuilder->getRestrictions()->removeAll();
            $updateBuilder
                ->update(self::TABLE_NAME)
                ->set('layout', $encoded, true, ParameterType::STRING)
                ->set('tstamp', $now, true, ParameterType::INTEGER)
                ->where(
                    $updateBuilder->expr()->eq(
                        'uid',
                        $updateBuilder->createNamedParameter($rowUid, ParameterType::INTEGER),
                    ),
                )
                ->executeStatement();

            return;
        }

        $insertBuilder = $txConnection->createQueryBuilder();
        $insertBuilder->getRestrictions()->removeAll();
        $insertBuilder
            ->insert(self::TABLE_NAME)
            ->values([
                'be_user' => $insertBuilder->createNamedParameter($backendUserId, ParameterType::INTEGER),
                'page_uid' => $insertBuilder->createNamedParameter($pageId, ParameterType::INTEGER),
                'scope' => $insertBuilder->createNamedParameter($scope, ParameterType::STRING),
                'layout' => $insertBuilder->createNamedParameter($encoded, ParameterType::STRING),
                'tstamp' => $insertBuilder->createNamedParameter($now, ParameterType::INTEGER),
            ], false)
            ->executeStatement();
    }

    /**
     * Delete the stored arrangement row for a backend user, page and scope.
     *
     * Returns `false` if the storage table does not exist yet.
     */
    public function delete(int $backendUserId, int $pageId, string $scope): bool
    {
        $connection = $this->getConnection();

        for ($attempt = 1; $attempt <= self::MAX_TRANSACTION_ATTEMPTS; $attempt++) {
            $queryBuilder = $connection->createQueryBuilder();
            $queryBuilder->getRestrictions()->removeAll();

            try {
                $queryBuilder
                    ->delete(self::TABLE_NAME)
                    ->where(
                        $queryBuilder->expr()->eq(
                            'be_user',
                            $queryBuilder->createNamedParameter($backendUserId, ParameterType::INTEGER),
                        ),
                        $queryBuilder->expr()->eq(
                            'page_uid',
                            $queryBuilder->createNamedParameter($pageId, ParameterType::INTEGER),
                        ),
                        $queryBuilder->expr()->eq(
                            'scope',
                            $queryBuilder->createNamedParameter($scope, ParameterType::STRING),
                        ),
                    )
                    ->executeStatement();

                return true;
            } catch (TableNotFoundException) {
                return false;
            } catch (RetryableException $exception) {
                if ($attempt >= self::MAX_TRANSACTION_ATTEMPTS) {
                    throw $exception;
                }
                usleep(self::RETRY_BASE_DELAY_MICROS * $attempt);
            } catch (DriverException $exception) {
                if (!$this->isRetryableSqliteLockException($connection, $exception) || $attempt >= self::MAX_TRANSACTION_ATTEMPTS) {
                    throw $exception;
                }
                usleep(self::RETRY_BASE_DELAY_MICROS * $attempt);
            }
        }

        return true;
    }

    /**
     * Merge submitted positions into existing ones (submitted wins) and cap at
     * `MAX_STORED_POSITIONS` entries.
     *
     * Entries are ordered from least-recently updated to most-recently updated:
     * each submitted entry is moved to the end, and when the total exceeds
     * 2 000, the oldest untouched entries at the front are dropped first.
     *
     * @param array<string, array{0: int, 1: int}> $existing
     * @param array<string, array{0: int, 1: int}> $submitted
     * @return array<string, array{0: int, 1: int}>
     */
    public static function mergePositions(array $existing, array $submitted): array
    {
        $merged = $existing;
        foreach ($submitted as $cardId => $coordinates) {
            unset($merged[$cardId]);
            $merged[$cardId] = $coordinates;
        }

        if (count($merged) > self::MAX_STORED_POSITIONS) {
            $merged = array_slice($merged, -self::MAX_STORED_POSITIONS, null, true);
        }

        return $merged;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchRowForUpdate(
        Connection $connection,
        int $backendUserId,
        int $pageId,
        string $scope,
    ): ?array {
        $queryBuilder = $connection->createQueryBuilder();
        $queryBuilder->getRestrictions()->removeAll();
        $queryBuilder
            ->select('uid', 'layout')
            ->from(self::TABLE_NAME)
            ->where(
                $queryBuilder->expr()->eq(
                    'be_user',
                    $queryBuilder->createNamedParameter($backendUserId, ParameterType::INTEGER),
                ),
                $queryBuilder->expr()->eq(
                    'page_uid',
                    $queryBuilder->createNamedParameter($pageId, ParameterType::INTEGER),
                ),
                $queryBuilder->expr()->eq(
                    'scope',
                    $queryBuilder->createNamedParameter($scope, ParameterType::STRING),
                ),
            )
            ->setMaxResults(1);

        if (!$connection->getDatabasePlatform() instanceof SQLitePlatform) {
            $queryBuilder->getConcreteQueryBuilder()->forUpdate();
        }

        $row = $queryBuilder->executeQuery()->fetchAssociative();

        return $row !== false ? $row : null;
    }

    /**
     * @return array<string, array{0: int, 1: int}>
     */
    private function decodePositions(mixed $rawLayout): array
    {
        if (!is_string($rawLayout) || $rawLayout === '' || strlen($rawLayout) > self::MAX_STORED_JSON_BYTES) {
            return [];
        }

        $decoded = json_decode($rawLayout, true, 16);
        if (!is_array($decoded)) {
            return [];
        }

        $positions = [];
        foreach ($decoded as $cardId => $coordinates) {
            if (!is_string($cardId) || CanvasLayoutValidator::parseCardId($cardId) === null) {
                continue;
            }
            $validCoordinates = CanvasLayoutValidator::extractValidCoordinates($coordinates);
            if ($validCoordinates === null) {
                continue;
            }
            $positions[$cardId] = $validCoordinates;
        }

        if (count($positions) > self::MAX_STORED_POSITIONS) {
            $positions = array_slice($positions, -self::MAX_STORED_POSITIONS, null, true);
        }

        return $positions;
    }

    private function isRetryableSqliteLockException(Connection $connection, DriverException $exception): bool
    {
        if (!$connection->getDatabasePlatform() instanceof SQLitePlatform) {
            return false;
        }

        $message = strtolower($exception->getMessage());

        return str_contains($message, 'database is locked') || str_contains($message, 'database table is locked');
    }

    private function getConnection(): Connection
    {
        return $this->connectionPool->getConnectionForTable(self::TABLE_NAME);
    }

    private function getCurrentTimestamp(): int
    {
        $timestamp = $this->context->getPropertyFromAspect('date', 'timestamp', time());

        return is_numeric($timestamp) ? max(0, (int)$timestamp) : time();
    }
}
