<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Service\Canvas;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Platform\PlatformInformation;
use TYPO3\CMS\Core\Localization\LanguageService;
use TYPO3\CMS\Core\Schema\Capability\FieldCapability;
use TYPO3\CMS\Core\Schema\Capability\LanguageAwareSchemaCapability;
use TYPO3\CMS\Core\Schema\Capability\TcaSchemaCapability;
use TYPO3\CMS\Core\Schema\Exception\UndefinedFieldException;
use TYPO3\CMS\Core\Schema\Field\FieldTypeInterface;
use TYPO3\CMS\Core\Schema\Field\GroupFieldType;
use TYPO3\CMS\Core\Schema\TcaSchemaFactory;
use TYPO3\CMS\Core\SingletonInterface;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use Webconsulting\RecordsListTypes\Service\RecordFieldPermissionService;
use Webconsulting\RecordsListTypes\Service\RecordSortingService;
use Webconsulting\RecordsListTypes\Service\TcaTableConfigurationService;
use Webconsulting\RecordsListTypes\Utility\ArrayUtility;

/**
 * Builds the relation graph between cards visible on the Canvas view.
 *
 * Reads relations from `sys_refindex` restricted to on-canvas sources and
 * targets, turns around opposite-side MM relations (such as categories),
 * respects field read permissions and translation grouping, and in workspaces
 * checks per-(record, field) workspace overrides separately and reads
 * turned-around MM tables directly where `sys_refindex` can keep removed
 * assignments.
 */
final readonly class RecordRelationGraphService implements SingletonInterface
{
    private const int PARAMETER_SAFETY_MARGIN = 50;

    public function __construct(
        private ConnectionPool $connectionPool,
        private Context $context,
        private TcaSchemaFactory $tcaSchemaFactory,
        private TcaTableConfigurationService $tcaConfigurationService,
        private RecordSortingService $recordSortingService,
        private RecordFieldPermissionService $fieldPermissionService,
    ) {}

    /**
     * Build links, per-card relation counts and text-alternative groups for the
     * given Canvas zones.
     *
     * @param list<array<string, mixed>> $zones
     * @return array{
     *     links: list<array{0: string, 1: string, 2: string}>,
     *     relationCountByCard: array<string, int>,
     *     relatedByCard: array<string, list<array{label: string, titles: list<string>}>>,
     * }
     */
    public function buildGraph(
        array $zones,
        ?BackendUserAuthentication $backendUser = null,
        ?int $workspaceId = null,
    ): array {
        $resolvedWorkspaceId = $workspaceId ?? $this->getCurrentWorkspaceId();
        $resolvedBackendUser = $backendUser ?? $this->getBackendUser();

        $index = $this->indexCanvas($zones, $resolvedWorkspaceId);
        if (count($index['cardInfos']) < 2) {
            return $this->emptyGraph($index['cardInfos']);
        }

        $refIndexRows = $this->fetchReferenceIndexRows($index, $resolvedWorkspaceId);
        $workspaceOverriddenFields = $resolvedWorkspaceId > 0
            ? $this->fetchWorkspaceOverriddenFields($index, $resolvedWorkspaceId)
            : [];
        $mmRelations = $resolvedWorkspaceId > 0
            ? $this->fetchWorkspaceOppositeMmRelations($index, $resolvedBackendUser)
            : [];

        return $this->resolveFromIndexedData(
            $index,
            $refIndexRows,
            $mmRelations,
            $resolvedBackendUser,
            $resolvedWorkspaceId,
            $workspaceOverriddenFields,
        );
    }

    /**
     * Pure resolution entry point for unit tests without database access.
     *
     * @param list<array<string, mixed>> $zones
     * @param list<array<string, mixed>> $refIndexRows
     * @param list<array{fromTable: string, fromUid: int, fromField: string, toTable: string, toUid: int}> $mmRelations
     * @param array<string, true> $workspaceOverriddenFields
     * @return array{
     *     links: list<array{0: string, 1: string, 2: string}>,
     *     relationCountByCard: array<string, int>,
     *     relatedByCard: array<string, list<array{label: string, titles: list<string>}>>,
     * }
     */
    public function resolveGraphFromRows(
        array $zones,
        array $refIndexRows,
        array $mmRelations = [],
        ?BackendUserAuthentication $backendUser = null,
        int $workspaceId = 0,
        array $workspaceOverriddenFields = [],
    ): array {
        $resolvedBackendUser = $backendUser ?? $this->getBackendUser();
        $index = $this->indexCanvas($zones, $workspaceId);
        if (count($index['cardInfos']) < 2) {
            return $this->emptyGraph($index['cardInfos']);
        }

        return $this->resolveFromIndexedData(
            $index,
            $refIndexRows,
            $mmRelations,
            $resolvedBackendUser,
            $workspaceId,
            $workspaceOverriddenFields,
        );
    }

    /**
     * Apply computed `relationCount` and `related` lists to Canvas zones
     * without mutating the original `table` payload inside each zone.
     *
     * @param list<array<string, mixed>> $zones
     * @param array{
     *     links: list<array{0: string, 1: string, 2: string}>,
     *     relationCountByCard: array<string, int>,
     *     relatedByCard: array<string, list<array{label: string, titles: list<string>}>>,
     * } $graph
     * @return list<array<string, mixed>>
     */
    public function applyGraphToZones(array $zones, array $graph): array
    {
        $counts = $graph['relationCountByCard'];
        $relatedByCard = $graph['relatedByCard'];

        $updatedZones = [];
        foreach ($zones as $zone) {
            $rawRecords = is_array($zone['records'] ?? null) ? $zone['records'] : [];
            $records = [];
            foreach ($rawRecords as $record) {
                if (!is_array($record)) {
                    continue;
                }
                $typedRecord = ArrayUtility::stringKeyArray($record);
                $cardId = ArrayUtility::stringValue($typedRecord['cardId'] ?? null);
                $typedRecord['relationCount'] = $cardId !== '' ? ($counts[$cardId] ?? 0) : 0;
                $typedRecord['related'] = $cardId !== '' ? ($relatedByCard[$cardId] ?? []) : [];
                $records[] = $typedRecord;
            }
            $zone['records'] = $records;
            $updatedZones[] = $zone;
        }

        return $updatedZones;
    }

    /**
     * @param list<array<string, mixed>> $zones
     * @return array{
     *     canvasTables: array<string, true>,
     *     tableTitles: array<string, string>,
     *     tableOrder: array<string, int>,
     *     cardInfos: array<string, array{cardId: string, table: string, title: string, order: int}>,
     *     liveSourceCardByTableAndUid: array<string, array<int, string>>,
     *     versionedSourceCardByTableAndUid: array<string, array<int, string>>,
     *     shownRowCardByTableAndUid: array<string, array<int, string>>,
     *     targetCardByTableAndUid: array<string, array<int, string>>,
     * }
     */
    private function indexCanvas(array $zones, int $workspaceId): array
    {
        $canvasTables = [];
        $tableTitles = [];
        $tableOrder = [];
        $cardInfos = [];
        $liveSourceCardByTableAndUid = [];
        $versionedSourceCardByTableAndUid = [];
        $shownRowCardByTableAndUid = [];
        $targetCardByTableAndUid = [];

        $zoneOrder = 0;
        $cardOrder = 0;
        foreach ($zones as $zone) {
            $tableName = ArrayUtility::stringValue($zone['tableName'] ?? null);
            if ($tableName === '') {
                continue;
            }

            if (!isset($tableOrder[$tableName])) {
                $tableOrder[$tableName] = $zoneOrder++;
            }
            $zoneTitle = ArrayUtility::stringValue($zone['title'] ?? null);
            $tableTitles[$tableName] = $zoneTitle !== '' ? $zoneTitle : $tableName;

            $records = is_array($zone['records'] ?? null) ? $zone['records'] : [];
            foreach ($records as $record) {
                if (!is_array($record)) {
                    continue;
                }
                $typedRecord = ArrayUtility::stringKeyArray($record);
                $rawRecord = is_array($typedRecord['rawRecord'] ?? null)
                    ? ArrayUtility::stringKeyArray($typedRecord['rawRecord'])
                    : [];
                $fallbackUid = ArrayUtility::intValue($typedRecord['uid'] ?? ($rawRecord['uid'] ?? null));
                $cardId = ArrayUtility::stringValue($typedRecord['cardId'] ?? null);
                if ($cardId === '') {
                    $identityUid = $this->recordSortingService->getWorkspaceRecordIdentity($rawRecord, $fallbackUid);
                    if ($identityUid === '' || $identityUid === '0') {
                        continue;
                    }
                    $cardId = $tableName . ':' . $identityUid;
                }

                $identity = $this->extractRecordWorkspaceIdentity($rawRecord, $fallbackUid, $workspaceId);
                if ($identity['shownRowUid'] <= 0) {
                    continue;
                }

                $canvasTables[$tableName] = true;
                if (!isset($cardInfos[$cardId])) {
                    $cardInfos[$cardId] = [
                        'cardId' => $cardId,
                        'table' => $tableName,
                        'title' => $this->resolveCardTitle(ArrayUtility::stringValue($typedRecord['title'] ?? null), $cardId),
                        'order' => $cardOrder++,
                    ];
                }

                $this->registerRowIdentity(
                    $tableName,
                    $cardId,
                    $identity,
                    $liveSourceCardByTableAndUid,
                    $versionedSourceCardByTableAndUid,
                    $shownRowCardByTableAndUid,
                    $targetCardByTableAndUid,
                );

                // Connected translations shown inside the card count as this card.
                $translations = is_array($typedRecord['translations'] ?? null) ? $typedRecord['translations'] : [];
                foreach ($translations as $slot) {
                    if (!is_array($slot) || ArrayUtility::stringValue($slot['state'] ?? null) !== 'translated') {
                        continue;
                    }
                    $typedSlot = ArrayUtility::stringKeyArray($slot);
                    $transRaw = is_array($typedSlot['rawRecord'] ?? null)
                        ? ArrayUtility::stringKeyArray($typedSlot['rawRecord'])
                        : [];
                    $transFallbackUid = ArrayUtility::intValue($typedSlot['uid'] ?? ($transRaw['uid'] ?? null));
                    $transIdentity = $this->extractRecordWorkspaceIdentity($transRaw, $transFallbackUid, $workspaceId);
                    if ($transIdentity['shownRowUid'] <= 0) {
                        continue;
                    }

                    $this->registerRowIdentity(
                        $tableName,
                        $cardId,
                        $transIdentity,
                        $liveSourceCardByTableAndUid,
                        $versionedSourceCardByTableAndUid,
                        $shownRowCardByTableAndUid,
                        $targetCardByTableAndUid,
                    );
                }
            }
        }

        return [
            'canvasTables' => $canvasTables,
            'tableTitles' => $tableTitles,
            'tableOrder' => $tableOrder,
            'cardInfos' => $cardInfos,
            'liveSourceCardByTableAndUid' => $liveSourceCardByTableAndUid,
            'versionedSourceCardByTableAndUid' => $versionedSourceCardByTableAndUid,
            'shownRowCardByTableAndUid' => $shownRowCardByTableAndUid,
            'targetCardByTableAndUid' => $targetCardByTableAndUid,
        ];
    }

    /**
     * @param array<string, mixed> $rawRecord
     * @return array{hasOwnWorkspaceRow: bool, shownRowUid: int, liveUid: ?int}
     */
    private function extractRecordWorkspaceIdentity(array $rawRecord, int $fallbackUid, int $workspaceId): array
    {
        $recordWorkspaceId = ArrayUtility::intValue($rawRecord['t3ver_wsid'] ?? null);
        $hasOwnWorkspaceRow = $workspaceId > 0 && $recordWorkspaceId === $workspaceId;

        $origUid = ArrayUtility::intValue($rawRecord['_ORIG_uid'] ?? null);
        $rowUid = ArrayUtility::intValue($rawRecord['uid'] ?? null, $fallbackUid);
        $shownRowUid = $origUid > 0 ? $origUid : $rowUid;

        $t3verOid = ArrayUtility::intValue($rawRecord['t3ver_oid'] ?? null);
        if ($t3verOid > 0) {
            $liveUid = $t3verOid;
        } elseif ($hasOwnWorkspaceRow) {
            $liveUid = null;
        } else {
            $liveUid = $shownRowUid > 0 ? $shownRowUid : null;
        }

        return [
            'hasOwnWorkspaceRow' => $hasOwnWorkspaceRow,
            'shownRowUid' => $shownRowUid,
            'liveUid' => $liveUid,
        ];
    }

    /**
     * @param array{hasOwnWorkspaceRow: bool, shownRowUid: int, liveUid: ?int} $identity
     * @param array<string, array<int, string>> $liveSourceCardByTableAndUid
     * @param array<string, array<int, string>> $versionedSourceCardByTableAndUid
     * @param array<string, array<int, string>> $shownRowCardByTableAndUid
     * @param array<string, array<int, string>> $targetCardByTableAndUid
     */
    private function registerRowIdentity(
        string $tableName,
        string $cardId,
        array $identity,
        array &$liveSourceCardByTableAndUid,
        array &$versionedSourceCardByTableAndUid,
        array &$shownRowCardByTableAndUid,
        array &$targetCardByTableAndUid,
    ): void {
        $shownRowUid = $identity['shownRowUid'];
        $liveUid = $identity['liveUid'];

        $shownRowCardByTableAndUid[$tableName][$shownRowUid] = $cardId;
        $targetCardByTableAndUid[$tableName][$shownRowUid] = $cardId;
        if ($liveUid !== null && $liveUid > 0) {
            $targetCardByTableAndUid[$tableName][$liveUid] = $cardId;
        }

        if ($identity['hasOwnWorkspaceRow']) {
            $versionedSourceCardByTableAndUid[$tableName][$shownRowUid] = $cardId;
        } else {
            $liveSourceCardByTableAndUid[$tableName][$shownRowUid] = $cardId;
        }
    }

    /**
     * Fetch candidate `sys_refindex` rows restricted to both source and target
     * `(table, uid)` pairs on the canvas in a single query for normal canvases.
     *
     * @param array{
     *     canvasTables: array<string, true>,
     *     tableTitles: array<string, string>,
     *     tableOrder: array<string, int>,
     *     cardInfos: array<string, array{cardId: string, table: string, title: string, order: int}>,
     *     liveSourceCardByTableAndUid: array<string, array<int, string>>,
     *     versionedSourceCardByTableAndUid: array<string, array<int, string>>,
     *     shownRowCardByTableAndUid: array<string, array<int, string>>,
     *     targetCardByTableAndUid: array<string, array<int, string>>,
     * } $index
     * @return list<array<string, mixed>>
     */
    private function fetchReferenceIndexRows(array $index, int $workspaceId): array
    {
        $sourceClauses = [];
        foreach ($index['versionedSourceCardByTableAndUid'] as $table => $uidMap) {
            $uids = array_keys($uidMap);
            if ($uids !== []) {
                $sourceClauses[] = ['table' => $table, 'uids' => $uids, 'versionedOnly' => true];
            }
        }
        foreach ($index['liveSourceCardByTableAndUid'] as $table => $uidMap) {
            $uids = array_keys($uidMap);
            if ($uids !== []) {
                $sourceClauses[] = ['table' => $table, 'uids' => $uids, 'versionedOnly' => false];
            }
        }

        $targetClauses = [];
        foreach ($index['targetCardByTableAndUid'] as $table => $uidMap) {
            $uids = array_values(array_filter(array_keys($uidMap), static fn(int $uid): bool => $uid > 0));
            if ($uids !== []) {
                $targetClauses[] = ['table' => $table, 'uids' => $uids];
            }
        }

        if ($sourceClauses === [] || $targetClauses === []) {
            return [];
        }

        $connection = $this->connectionPool->getConnectionForTable('sys_refindex');
        $fixedParamCount = 4 + ($workspaceId === 0 ? 1 : 0);
        $totalParamBudget = max(
            100,
            PlatformInformation::getMaxBindParameters($connection->getDatabasePlatform()) - self::PARAMETER_SAFETY_MARGIN - $fixedParamCount,
        );

        $sourceParamsNeeded = 0;
        foreach ($sourceClauses as $clause) {
            $sourceParamsNeeded += count($clause['uids']) + 3;
        }
        $targetParamsNeeded = 0;
        foreach ($targetClauses as $clause) {
            $targetParamsNeeded += count($clause['uids']) + 1;
        }

        if ($sourceParamsNeeded + $targetParamsNeeded <= $totalParamBudget) {
            $sourceBatches = [$sourceClauses];
            $targetBatches = [$targetClauses];
        } else {
            $sourceBudget = max(50, intdiv($totalParamBudget, 2));
            $targetBudget = max(50, $totalParamBudget - $sourceBudget);
            $sourceBatches = $this->packSourceClauses($sourceClauses, $sourceBudget);
            $targetBatches = $this->packTableUidClauses($targetClauses, $targetBudget);
        }

        $rows = [];

        foreach ($sourceBatches as $sourceBatch) {
            foreach ($targetBatches as $targetBatch) {
                $queryBuilder = $connection->createQueryBuilder();
                $queryBuilder->getRestrictions()->removeAll();
                $expr = $queryBuilder->expr();

                $sourceOrConditions = [];
                foreach ($sourceBatch as $clause) {
                    $branchParts = [
                        $expr->eq('tablename', $queryBuilder->createNamedParameter($clause['table'], ParameterType::STRING)),
                        $expr->in('recuid', $queryBuilder->createNamedParameter($clause['uids'], ArrayParameterType::INTEGER)),
                    ];
                    if ($workspaceId > 0) {
                        if ($clause['versionedOnly']) {
                            $branchParts[] = $expr->eq('workspace', $queryBuilder->createNamedParameter($workspaceId, ParameterType::INTEGER));
                        } else {
                            $branchParts[] = $expr->in('workspace', $queryBuilder->createNamedParameter([0, $workspaceId], ArrayParameterType::INTEGER));
                        }
                    }
                    $sourceOrConditions[] = (string)$expr->and(...$branchParts);
                }

                $targetOrConditions = [];
                foreach ($targetBatch as $clause) {
                    $targetOrConditions[] = (string)$expr->and(
                        $expr->eq('ref_table', $queryBuilder->createNamedParameter($clause['table'], ParameterType::STRING)),
                        $expr->in('ref_uid', $queryBuilder->createNamedParameter($clause['uids'], ArrayParameterType::INTEGER)),
                    );
                }

                $whereConditions = [
                    $expr->eq('softref_key', $queryBuilder->createNamedParameter('', ParameterType::STRING)),
                    $expr->neq('ref_table', $queryBuilder->createNamedParameter('_STRING', ParameterType::STRING)),
                    $expr->neq('ref_table', $queryBuilder->createNamedParameter('', ParameterType::STRING)),
                    $expr->gt('ref_uid', $queryBuilder->createNamedParameter(0, ParameterType::INTEGER)),
                    (string)$expr->or(...$sourceOrConditions),
                    (string)$expr->or(...$targetOrConditions),
                ];
                if ($workspaceId === 0) {
                    $whereConditions[] = $expr->eq('workspace', $queryBuilder->createNamedParameter(0, ParameterType::INTEGER));
                }

                $result = $queryBuilder
                    ->select('tablename', 'recuid', 'field', 'workspace', 'ref_table', 'ref_uid', 'ref_field')
                    ->from('sys_refindex')
                    ->where(...$whereConditions)
                    ->executeQuery();

                while ($row = $result->fetchAssociative()) {
                    $rows[] = ArrayUtility::stringKeyArray($row);
                }
            }
        }

        return $rows;
    }

    /**
     * In a workspace, determine which `(tablename, recuid, field)` tuples of
     * unversioned live cards have any `workspace = $workspaceId` rows in
     * `sys_refindex` without fetching all target rows. This ensures workspace
     * rows targeting off-canvas records still switch off stale live rows.
     *
     * @param array{
     *     canvasTables: array<string, true>,
     *     tableTitles: array<string, string>,
     *     tableOrder: array<string, int>,
     *     cardInfos: array<string, array{cardId: string, table: string, title: string, order: int}>,
     *     liveSourceCardByTableAndUid: array<string, array<int, string>>,
     *     versionedSourceCardByTableAndUid: array<string, array<int, string>>,
     *     shownRowCardByTableAndUid: array<string, array<int, string>>,
     *     targetCardByTableAndUid: array<string, array<int, string>>,
     * } $index
     * @return array<string, true>
     */
    private function fetchWorkspaceOverriddenFields(array $index, int $workspaceId): array
    {
        $liveSourceClauses = [];
        foreach ($index['liveSourceCardByTableAndUid'] as $table => $uidMap) {
            $uids = array_keys($uidMap);
            if ($uids !== []) {
                $liveSourceClauses[] = ['table' => $table, 'uids' => $uids];
            }
        }

        if ($liveSourceClauses === []) {
            return [];
        }

        $connection = $this->connectionPool->getConnectionForTable('sys_refindex');
        $maxParams = max(
            50,
            PlatformInformation::getMaxBindParameters($connection->getDatabasePlatform()) - self::PARAMETER_SAFETY_MARGIN - 5,
        );

        $batches = $this->packTableUidClauses($liveSourceClauses, $maxParams);
        /** @var array<string, true> $overridden */
        $overridden = [];

        foreach ($batches as $batch) {
            $queryBuilder = $connection->createQueryBuilder();
            $queryBuilder->getRestrictions()->removeAll();
            $expr = $queryBuilder->expr();

            $orConditions = [];
            foreach ($batch as $clause) {
                $orConditions[] = (string)$expr->and(
                    $expr->eq('tablename', $queryBuilder->createNamedParameter($clause['table'], ParameterType::STRING)),
                    $expr->in('recuid', $queryBuilder->createNamedParameter($clause['uids'], ArrayParameterType::INTEGER)),
                );
            }

            $result = $queryBuilder
                ->select('tablename', 'recuid', 'field')
                ->distinct()
                ->from('sys_refindex')
                ->where(
                    $expr->eq('workspace', $queryBuilder->createNamedParameter($workspaceId, ParameterType::INTEGER)),
                    $expr->eq('softref_key', $queryBuilder->createNamedParameter('', ParameterType::STRING)),
                    $expr->neq('ref_table', $queryBuilder->createNamedParameter('_STRING', ParameterType::STRING)),
                    $expr->neq('ref_table', $queryBuilder->createNamedParameter('', ParameterType::STRING)),
                    $expr->gt('ref_uid', $queryBuilder->createNamedParameter(0, ParameterType::INTEGER)),
                    (string)$expr->or(...$orConditions),
                )
                ->executeQuery();

            while ($row = $result->fetchAssociative()) {
                $table = ArrayUtility::stringValue($row['tablename'] ?? null);
                $uid = ArrayUtility::intValue($row['recuid'] ?? null);
                $field = ArrayUtility::stringValue($row['field'] ?? null);
                if ($table !== '' && $uid > 0 && $field !== '') {
                    $overridden[$table . "\0" . $uid . "\0" . $field] = true;
                }
            }
        }

        return $overridden;
    }

    /**
     * @param list<array{table: string, uids: list<int>}> $clauses
     * @return list<list<array{table: string, uids: list<int>}>>
     */
    private function packTableUidClauses(array $clauses, int $maxParams): array
    {
        $batches = [];
        $currentBatch = [];
        $currentCount = 0;

        foreach ($clauses as $clause) {
            $overhead = 1;
            $remainingUids = $clause['uids'];

            while ($remainingUids !== []) {
                $available = $maxParams - $currentCount - $overhead;
                if ($available < 1 && $currentBatch !== []) {
                    $batches[] = $currentBatch;
                    $currentBatch = [];
                    $currentCount = 0;
                    $available = $maxParams - $overhead;
                }

                $take = max(1, $available);
                $chunk = array_slice($remainingUids, 0, $take);
                $remainingUids = array_slice($remainingUids, $take);

                $currentBatch[] = [
                    'table' => $clause['table'],
                    'uids' => $chunk,
                ];
                $currentCount += count($chunk) + $overhead;

                if ($remainingUids !== []) {
                    $batches[] = $currentBatch;
                    $currentBatch = [];
                    $currentCount = 0;
                }
            }
        }

        if ($currentBatch !== []) {
            $batches[] = $currentBatch;
        }

        return $batches;
    }

    /**
     * @param list<array{table: string, uids: list<int>, versionedOnly: bool}> $clauses
     * @return list<list<array{table: string, uids: list<int>, versionedOnly: bool}>>
     */
    private function packSourceClauses(array $clauses, int $maxParams): array
    {
        $batches = [];
        $currentBatch = [];
        $currentCount = 0;

        foreach ($clauses as $clause) {
            $overhead = 3;
            $remainingUids = $clause['uids'];

            while ($remainingUids !== []) {
                $available = $maxParams - $currentCount - $overhead;
                if ($available < 1 && $currentBatch !== []) {
                    $batches[] = $currentBatch;
                    $currentBatch = [];
                    $currentCount = 0;
                    $available = $maxParams - $overhead;
                }

                $take = max(1, $available);
                $chunk = array_slice($remainingUids, 0, $take);
                $remainingUids = array_slice($remainingUids, $take);

                $currentBatch[] = [
                    'table' => $clause['table'],
                    'uids' => $chunk,
                    'versionedOnly' => $clause['versionedOnly'],
                ];
                $currentCount += count($chunk) + $overhead;

                if ($remainingUids !== []) {
                    $batches[] = $currentBatch;
                    $currentBatch = [];
                    $currentCount = 0;
                }
            }
        }

        if ($currentBatch !== []) {
            $batches[] = $currentBatch;
        }

        return $batches;
    }

    /**
     * In workspaces, read turned-around MM relations (such as categories)
     * directly from their MM tables in one query per MM table involved.
     *
     * @param array{
     *     canvasTables: array<string, true>,
     *     tableTitles: array<string, string>,
     *     tableOrder: array<string, int>,
     *     cardInfos: array<string, array{cardId: string, table: string, title: string, order: int}>,
     *     liveSourceCardByTableAndUid: array<string, array<int, string>>,
     *     versionedSourceCardByTableAndUid: array<string, array<int, string>>,
     *     shownRowCardByTableAndUid: array<string, array<int, string>>,
     *     targetCardByTableAndUid: array<string, array<int, string>>,
     * } $index
     * @return list<array{fromTable: string, fromUid: int, fromField: string, toTable: string, toUid: int}>
     */
    private function fetchWorkspaceOppositeMmRelations(array $index, ?BackendUserAuthentication $backendUser): array
    {
        $descriptorsByMmTable = $this->collectOppositeMmDescriptors($index['canvasTables'], $backendUser);
        if ($descriptorsByMmTable === []) {
            return [];
        }

        $relations = [];
        foreach ($descriptorsByMmTable as $mmTable => $descriptors) {
            $activeDescriptors = [];
            $localUidSet = [];
            $selectColumns = ['uid_local' => true, 'uid_foreign' => true];

            foreach ($descriptors as $descriptor) {
                $fromUids = array_keys($index['shownRowCardByTableAndUid'][$descriptor['fromTable']] ?? []);
                $toUids = array_keys($index['targetCardByTableAndUid'][$descriptor['toTable']] ?? []);
                if ($fromUids === [] || $toUids === []) {
                    continue;
                }
                $descriptor['fromUids'] = $fromUids;
                $activeDescriptors[] = $descriptor;
                foreach ($toUids as $toUid) {
                    $localUidSet[$toUid] = true;
                }
                foreach (array_keys($descriptor['mmMatchFields']) as $matchColumn) {
                    $selectColumns[$matchColumn] = true;
                }
                if ($descriptor['requiresTablenames']) {
                    $selectColumns['tablenames'] = true;
                }
            }

            if ($activeDescriptors === [] || $localUidSet === []) {
                continue;
            }

            $allLocalUids = array_keys($localUidSet);
            $connection = $this->connectionPool->getConnectionForTable($mmTable);
            $maxParams = max(
                50,
                PlatformInformation::getMaxBindParameters($connection->getDatabasePlatform()) - self::PARAMETER_SAFETY_MARGIN,
            );
            $localChunkSize = max(1, (int)floor($maxParams / 2));

            foreach (array_chunk($allLocalUids, $localChunkSize) as $localUidChunk) {
                $foreignBudget = max(10, $maxParams - count($localUidChunk));
                $descriptorBatches = $this->packMmDescriptorBatches($activeDescriptors, $foreignBudget);

                foreach ($descriptorBatches as $descriptorBatch) {
                    $queryBuilder = $connection->createQueryBuilder();
                    $queryBuilder->getRestrictions()->removeAll();
                    $expr = $queryBuilder->expr();

                    $orConditions = [];
                    foreach ($descriptorBatch as $descriptor) {
                        $branch = [
                            $expr->in('uid_foreign', $queryBuilder->createNamedParameter($descriptor['fromUids'], ArrayParameterType::INTEGER)),
                        ];
                        foreach ($descriptor['mmMatchFields'] as $column => $value) {
                            $branch[] = $expr->eq($column, $queryBuilder->createNamedParameter($value, ParameterType::STRING));
                        }
                        if ($descriptor['requiresTablenames']) {
                            if ($descriptor['allowEmptyTablenames']) {
                                $branch[] = (string)$expr->or(
                                    $expr->eq('tablenames', $queryBuilder->createNamedParameter($descriptor['fromTable'], ParameterType::STRING)),
                                    $expr->eq('tablenames', $queryBuilder->createNamedParameter('', ParameterType::STRING)),
                                );
                            } else {
                                $branch[] = $expr->eq('tablenames', $queryBuilder->createNamedParameter($descriptor['fromTable'], ParameterType::STRING));
                            }
                        }
                        $orConditions[] = (string)$expr->and(...$branch);
                    }

                    $result = $queryBuilder
                        ->select(...array_keys($selectColumns))
                        ->from($mmTable)
                        ->where(
                            $expr->in('uid_local', $queryBuilder->createNamedParameter($localUidChunk, ArrayParameterType::INTEGER)),
                            (string)$expr->or(...$orConditions),
                        )
                        ->executeQuery();

                    while ($row = $result->fetchAssociative()) {
                        $uidLocal = ArrayUtility::intValue($row['uid_local'] ?? null);
                        $uidForeign = ArrayUtility::intValue($row['uid_foreign'] ?? null);
                        if ($uidLocal <= 0 || $uidForeign <= 0) {
                            continue;
                        }
                        foreach ($descriptorBatch as $descriptor) {
                            if (!$this->mmRowMatchesDescriptor($row, $descriptor, $index)) {
                                continue;
                            }
                            $relations[] = [
                                'fromTable' => $descriptor['fromTable'],
                                'fromUid' => $uidForeign,
                                'fromField' => $descriptor['fromField'],
                                'toTable' => $descriptor['toTable'],
                                'toUid' => $uidLocal,
                            ];
                        }
                    }
                }
            }
        }

        return $relations;
    }

    /**
     * @param list<array{
     *     fromTable: string,
     *     fromField: string,
     *     toTable: string,
     *     mmMatchFields: array<string, string>,
     *     requiresTablenames: bool,
     *     allowEmptyTablenames: bool,
     *     fromUids: list<int>,
     * }> $descriptors
     * @return list<list<array{
     *     fromTable: string,
     *     fromField: string,
     *     toTable: string,
     *     mmMatchFields: array<string, string>,
     *     requiresTablenames: bool,
     *     allowEmptyTablenames: bool,
     *     fromUids: list<int>,
     * }>>
     */
    private function packMmDescriptorBatches(array $descriptors, int $maxParams): array
    {
        $batches = [];
        $currentBatch = [];
        $currentCount = 0;

        foreach ($descriptors as $descriptor) {
            $overhead = count($descriptor['mmMatchFields']) + ($descriptor['requiresTablenames'] ? 2 : 0) + 1;
            $remainingUids = $descriptor['fromUids'];

            while ($remainingUids !== []) {
                $available = $maxParams - $currentCount - $overhead;
                if ($available < 1 && $currentBatch !== []) {
                    $batches[] = $currentBatch;
                    $currentBatch = [];
                    $currentCount = 0;
                    $available = $maxParams - $overhead;
                }

                $take = max(1, $available);
                $chunk = array_slice($remainingUids, 0, $take);
                $remainingUids = array_slice($remainingUids, $take);

                $chunkDescriptor = $descriptor;
                $chunkDescriptor['fromUids'] = $chunk;
                $currentBatch[] = $chunkDescriptor;
                $currentCount += count($chunk) + $overhead;

                if ($remainingUids !== []) {
                    $batches[] = $currentBatch;
                    $currentBatch = [];
                    $currentCount = 0;
                }
            }
        }

        if ($currentBatch !== []) {
            $batches[] = $currentBatch;
        }

        return $batches;
    }

    /**
     * @param array<string, mixed> $row
     * @param array{
     *     fromTable: string,
     *     fromField: string,
     *     toTable: string,
     *     mmMatchFields: array<string, string>,
     *     requiresTablenames: bool,
     *     allowEmptyTablenames: bool,
     *     fromUids: list<int>,
     * } $descriptor
     * @param array{
     *     canvasTables: array<string, true>,
     *     tableTitles: array<string, string>,
     *     tableOrder: array<string, int>,
     *     cardInfos: array<string, array{cardId: string, table: string, title: string, order: int}>,
     *     liveSourceCardByTableAndUid: array<string, array<int, string>>,
     *     versionedSourceCardByTableAndUid: array<string, array<int, string>>,
     *     shownRowCardByTableAndUid: array<string, array<int, string>>,
     *     targetCardByTableAndUid: array<string, array<int, string>>,
     * } $index
     */
    private function mmRowMatchesDescriptor(array $row, array $descriptor, array $index): bool
    {
        $uidLocal = ArrayUtility::intValue($row['uid_local'] ?? null);
        $uidForeign = ArrayUtility::intValue($row['uid_foreign'] ?? null);
        if (!isset($index['shownRowCardByTableAndUid'][$descriptor['fromTable']][$uidForeign])) {
            return false;
        }
        if (!isset($index['targetCardByTableAndUid'][$descriptor['toTable']][$uidLocal])) {
            return false;
        }

        foreach ($descriptor['mmMatchFields'] as $column => $expectedValue) {
            if (ArrayUtility::stringValue($row[$column] ?? null) !== $expectedValue) {
                return false;
            }
        }

        if ($descriptor['requiresTablenames']) {
            $rowTable = ArrayUtility::stringValue($row['tablenames'] ?? null);
            if ($rowTable !== $descriptor['fromTable'] && !($descriptor['allowEmptyTablenames'] && $rowTable === '')) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, true> $canvasTables
     * @return array<string, list<array{
     *     fromTable: string,
     *     fromField: string,
     *     toTable: string,
     *     mmMatchFields: array<string, string>,
     *     requiresTablenames: bool,
     *     allowEmptyTablenames: bool,
     * }>>
     */
    private function collectOppositeMmDescriptors(array $canvasTables, ?BackendUserAuthentication $backendUser): array
    {
        $byMmTable = [];
        foreach (array_keys($canvasTables) as $fromTable) {
            if (!$this->tcaSchemaFactory->has($fromTable)) {
                continue;
            }
            $schema = $this->tcaSchemaFactory->get($fromTable);
            foreach ($schema->getFields() as $field) {
                $fieldName = $field->getName();
                $config = $field->getConfiguration();
                $mmTable = is_string($config['MM'] ?? null) ? trim($config['MM']) : '';
                $mmOppositeField = is_string($config['MM_opposite_field'] ?? null) ? trim($config['MM_opposite_field']) : '';
                if ($mmTable === '' || $mmOppositeField === '') {
                    continue;
                }

                $toTable = $this->resolveOppositeMmTargetTable($field, $config);
                if ($toTable === '' || !isset($canvasTables[$toTable])) {
                    continue;
                }
                if (!$this->isMatchingLocalMmField($toTable, $mmOppositeField, $mmTable)) {
                    continue;
                }
                if ($this->isExcludedRelationField($fromTable, $fieldName)) {
                    continue;
                }
                if (!$this->canUserReadField($fromTable, $fieldName, $backendUser)) {
                    continue;
                }

                $mmMatchFields = [];
                if (is_array($config['MM_match_fields'] ?? null)) {
                    foreach ($config['MM_match_fields'] as $column => $value) {
                        if (is_string($column) && $column !== '' && is_scalar($value)) {
                            $mmMatchFields[$column] = (string)$value;
                        }
                    }
                }

                $requiresTablenames = false;
                $allowEmptyTablenames = false;
                if (!array_key_exists('tablenames', $mmMatchFields)) {
                    [$requiresTablenames, $allowEmptyTablenames] = $this->resolveMultiTableTablenamesRequirement(
                        $toTable,
                        $mmOppositeField,
                        $fromTable,
                    );
                }

                $byMmTable[$mmTable][] = [
                    'fromTable' => $fromTable,
                    'fromField' => $fieldName,
                    'toTable' => $toTable,
                    'mmMatchFields' => $mmMatchFields,
                    'requiresTablenames' => $requiresTablenames,
                    'allowEmptyTablenames' => $allowEmptyTablenames,
                ];
            }
        }

        return $byMmTable;
    }

    /**
     * @param array{
     *     canvasTables: array<string, true>,
     *     tableTitles: array<string, string>,
     *     tableOrder: array<string, int>,
     *     cardInfos: array<string, array{cardId: string, table: string, title: string, order: int}>,
     *     liveSourceCardByTableAndUid: array<string, array<int, string>>,
     *     versionedSourceCardByTableAndUid: array<string, array<int, string>>,
     *     shownRowCardByTableAndUid: array<string, array<int, string>>,
     *     targetCardByTableAndUid: array<string, array<int, string>>,
     * } $index
     * @param list<array<string, mixed>> $refIndexRows
     * @param list<array{fromTable: string, fromUid: int, fromField: string, toTable: string, toUid: int}> $mmRelations
     * @param array<string, true> $workspaceOverriddenFields
     * @return array{
     *     links: list<array{0: string, 1: string, 2: string}>,
     *     relationCountByCard: array<string, int>,
     *     relatedByCard: array<string, list<array{label: string, titles: list<string>}>>,
     * }
     */
    private function resolveFromIndexedData(
        array $index,
        array $refIndexRows,
        array $mmRelations,
        ?BackendUserAuthentication $backendUser,
        int $workspaceId,
        array $workspaceOverriddenFields = [],
    ): array {
        $selectedRefIndexRows = $this->selectEffectiveReferenceIndexRows(
            $index,
            $refIndexRows,
            $workspaceId,
            $workspaceOverriddenFields,
        );

        /** @var array<string, array{fromCardId: string, toCardId: string, fromTable: string, fromField: string}> $edgesByKey */
        $edgesByKey = [];
        /** @var array<string, list<string>> $oppositeFieldsCache */
        $oppositeFieldsCache = [];
        /** @var array<string, bool> $currentFieldCache */
        $currentFieldCache = [];
        /** @var array<string, bool> $excludedFieldCache */
        $excludedFieldCache = [];
        /** @var array<string, bool> $permissionCache */
        $permissionCache = [];

        foreach ($selectedRefIndexRows as $row) {
            if (ArrayUtility::stringValue($row['softref_key'] ?? null) !== '') {
                continue;
            }
            $tableA = ArrayUtility::stringValue($row['tablename'] ?? null);
            $uidA = ArrayUtility::intValue($row['recuid'] ?? null);
            $fieldF = ArrayUtility::stringValue($row['field'] ?? null);
            $tableB = ArrayUtility::stringValue($row['ref_table'] ?? null);
            $uidB = ArrayUtility::intValue($row['ref_uid'] ?? null);
            $refField = ArrayUtility::stringValue($row['ref_field'] ?? null);

            if ($tableA === '' || $uidA <= 0 || $fieldF === '' || $tableB === '' || $tableB === '_STRING' || $uidB <= 0) {
                continue;
            }

            $cardA = $index['versionedSourceCardByTableAndUid'][$tableA][$uidA]
                ?? $index['liveSourceCardByTableAndUid'][$tableA][$uidA]
                ?? null;
            $cardB = $index['targetCardByTableAndUid'][$tableB][$uidB] ?? null;
            if ($cardA === null || $cardB === null) {
                continue;
            }

            $sourceFieldCacheKey = $tableA . "\0" . $fieldF;
            if (!array_key_exists($sourceFieldCacheKey, $currentFieldCache)) {
                $currentFieldCache[$sourceFieldCacheKey] = $this->hasCurrentTcaField($tableA, $fieldF);
            }
            if (!$currentFieldCache[$sourceFieldCacheKey]) {
                continue;
            }

            $oppositeCacheKey = $tableB . "\0" . $tableA . "\0" . $fieldF;
            if (!array_key_exists($oppositeCacheKey, $oppositeFieldsCache)) {
                $oppositeFieldsCache[$oppositeCacheKey] = $this->findOppositeMmFields($tableB, $tableA, $fieldF);
            }
            $oppositeCandidates = $oppositeFieldsCache[$oppositeCacheKey];

            $isTurnedAround = false;
            $fromTable = $tableA;
            $fromCardId = $cardA;
            $toCardId = $cardB;
            $fromField = $fieldF;

            if ($refField !== '') {
                if (in_array($refField, $oppositeCandidates, true)) {
                    $isTurnedAround = true;
                    $fromTable = $tableB;
                    $fromCardId = $cardB;
                    $toCardId = $cardA;
                    $fromField = $refField;
                } elseif (!$this->matchesLocalMmFieldName($tableA, $fieldF, $refField)) {
                    // Stale turned-around MM row whose opposite field no longer exists
                    // (or no longer targets `$tableA.$fieldF`).
                    continue;
                }
            } elseif ($oppositeCandidates !== []) {
                if (count($oppositeCandidates) > 1) {
                    // Ambiguous opposite-side MM row without ref_field: leave out.
                    continue;
                }
                $isTurnedAround = true;
                $fromTable = $tableB;
                $fromCardId = $cardB;
                $toCardId = $cardA;
                $fromField = $oppositeCandidates[0];
            }

            // In a workspace, turned-around MM relations come directly from the MM table.
            if ($isTurnedAround && $workspaceId > 0) {
                continue;
            }

            if ($fromCardId === $toCardId) {
                continue;
            }

            $fieldCacheKey = $fromTable . "\0" . $fromField;
            if (!array_key_exists($fieldCacheKey, $currentFieldCache)) {
                $currentFieldCache[$fieldCacheKey] = $this->hasCurrentTcaField($fromTable, $fromField);
            }
            if (!$currentFieldCache[$fieldCacheKey]) {
                continue;
            }

            if (!array_key_exists($fieldCacheKey, $excludedFieldCache)) {
                $excludedFieldCache[$fieldCacheKey] = $this->isExcludedRelationField($fromTable, $fromField);
            }
            if ($excludedFieldCache[$fieldCacheKey]) {
                continue;
            }

            if (!array_key_exists($fieldCacheKey, $permissionCache)) {
                $permissionCache[$fieldCacheKey] = $this->canUserReadField($fromTable, $fromField, $backendUser);
            }
            if (!$permissionCache[$fieldCacheKey]) {
                continue;
            }

            $edgeKey = $fromCardId . "\0" . $toCardId . "\0" . $fromField;
            $edgesByKey[$edgeKey] = [
                'fromCardId' => $fromCardId,
                'toCardId' => $toCardId,
                'fromTable' => $fromTable,
                'fromField' => $fromField,
            ];
        }

        foreach ($mmRelations as $mmRelation) {
            $fromTable = $mmRelation['fromTable'];
            $fromUid = $mmRelation['fromUid'];
            $fromField = $mmRelation['fromField'];
            $toTable = $mmRelation['toTable'];
            $toUid = $mmRelation['toUid'];

            $fromCardId = $index['shownRowCardByTableAndUid'][$fromTable][$fromUid] ?? null;
            $toCardId = $index['targetCardByTableAndUid'][$toTable][$toUid] ?? null;
            if ($fromCardId === null || $toCardId === null || $fromCardId === $toCardId) {
                continue;
            }

            $fieldCacheKey = $fromTable . "\0" . $fromField;
            if (!array_key_exists($fieldCacheKey, $currentFieldCache)) {
                $currentFieldCache[$fieldCacheKey] = $this->hasCurrentTcaField($fromTable, $fromField);
            }
            if (!$currentFieldCache[$fieldCacheKey]) {
                continue;
            }

            if (!array_key_exists($fieldCacheKey, $excludedFieldCache)) {
                $excludedFieldCache[$fieldCacheKey] = $this->isExcludedRelationField($fromTable, $fromField);
            }
            if ($excludedFieldCache[$fieldCacheKey]) {
                continue;
            }

            if (!array_key_exists($fieldCacheKey, $permissionCache)) {
                $permissionCache[$fieldCacheKey] = $this->canUserReadField($fromTable, $fromField, $backendUser);
            }
            if (!$permissionCache[$fieldCacheKey]) {
                continue;
            }

            $edgeKey = $fromCardId . "\0" . $toCardId . "\0" . $fromField;
            $edgesByKey[$edgeKey] = [
                'fromCardId' => $fromCardId,
                'toCardId' => $toCardId,
                'fromTable' => $fromTable,
                'fromField' => $fromField,
            ];
        }

        $cardInfos = $index['cardInfos'];
        $edges = array_values($edgesByKey);
        usort(
            $edges,
            static function (array $left, array $right) use ($cardInfos): int {
                $fromOrder = ($cardInfos[$left['fromCardId']]['order'] ?? PHP_INT_MAX)
                    <=> ($cardInfos[$right['fromCardId']]['order'] ?? PHP_INT_MAX);
                if ($fromOrder !== 0) {
                    return $fromOrder;
                }
                $fieldOrder = strcmp($left['fromField'], $right['fromField']);
                if ($fieldOrder !== 0) {
                    return $fieldOrder;
                }

                return ($cardInfos[$left['toCardId']]['order'] ?? PHP_INT_MAX)
                    <=> ($cardInfos[$right['toCardId']]['order'] ?? PHP_INT_MAX);
            },
        );

        return $this->assembleOutput($edges, $index);
    }

    /**
     * Decide per `(tablename, recuid, field)` which `sys_refindex` rows count
     * before filtering targets to the canvas.
     *
     * @param array{
     *     canvasTables: array<string, true>,
     *     tableTitles: array<string, string>,
     *     tableOrder: array<string, int>,
     *     cardInfos: array<string, array{cardId: string, table: string, title: string, order: int}>,
     *     liveSourceCardByTableAndUid: array<string, array<int, string>>,
     *     versionedSourceCardByTableAndUid: array<string, array<int, string>>,
     *     shownRowCardByTableAndUid: array<string, array<int, string>>,
     *     targetCardByTableAndUid: array<string, array<int, string>>,
     * } $index
     * @param list<array<string, mixed>> $refIndexRows
     * @param array<string, true> $workspaceOverriddenFields
     * @return list<array<string, mixed>>
     */
    private function selectEffectiveReferenceIndexRows(
        array $index,
        array $refIndexRows,
        int $workspaceId,
        array $workspaceOverriddenFields = [],
    ): array {
        if ($workspaceId === 0) {
            $liveOnly = [];
            foreach ($refIndexRows as $row) {
                if (ArrayUtility::intValue($row['workspace'] ?? null) === 0) {
                    $liveOnly[] = $row;
                }
            }

            return $liveOnly;
        }

        /** @var array<string, array{table: string, uid: int, workspaceRows: list<array<string, mixed>>, liveRows: list<array<string, mixed>>}> $grouped */
        $grouped = [];
        foreach ($refIndexRows as $row) {
            if (ArrayUtility::stringValue($row['softref_key'] ?? null) !== '') {
                continue;
            }
            if (ArrayUtility::stringValue($row['ref_table'] ?? null) === '_STRING') {
                continue;
            }
            $table = ArrayUtility::stringValue($row['tablename'] ?? null);
            $uid = ArrayUtility::intValue($row['recuid'] ?? null);
            $field = ArrayUtility::stringValue($row['field'] ?? null);
            $rowWorkspace = ArrayUtility::intValue($row['workspace'] ?? null);

            if ($table === '' || $uid <= 0 || $field === '') {
                continue;
            }
            if ($rowWorkspace !== 0 && $rowWorkspace !== $workspaceId) {
                continue;
            }

            $key = $table . "\0" . $uid . "\0" . $field;
            if (!isset($grouped[$key])) {
                $grouped[$key] = [
                    'table' => $table,
                    'uid' => $uid,
                    'workspaceRows' => [],
                    'liveRows' => [],
                ];
            }
            if ($rowWorkspace === $workspaceId) {
                $grouped[$key]['workspaceRows'][] = $row;
            } else {
                $grouped[$key]['liveRows'][] = $row;
            }
        }

        $selected = [];
        foreach ($grouped as $key => $bucket) {
            $table = $bucket['table'];
            $uid = $bucket['uid'];

            if (isset($index['versionedSourceCardByTableAndUid'][$table][$uid])) {
                foreach ($bucket['workspaceRows'] as $row) {
                    $selected[] = $row;
                }
                continue;
            }

            if (isset($index['liveSourceCardByTableAndUid'][$table][$uid])) {
                $hasWorkspaceRows = $bucket['workspaceRows'] !== []
                    || isset($workspaceOverriddenFields[$key]);
                $chosen = $hasWorkspaceRows ? $bucket['workspaceRows'] : $bucket['liveRows'];
                foreach ($chosen as $row) {
                    $selected[] = $row;
                }
            }
        }

        return $selected;
    }

    /**
     * @param list<array{fromCardId: string, toCardId: string, fromTable: string, fromField: string}> $edges
     * @param array{
     *     canvasTables: array<string, true>,
     *     tableTitles: array<string, string>,
     *     tableOrder: array<string, int>,
     *     cardInfos: array<string, array{cardId: string, table: string, title: string, order: int}>,
     *     liveSourceCardByTableAndUid: array<string, array<int, string>>,
     *     versionedSourceCardByTableAndUid: array<string, array<int, string>>,
     *     shownRowCardByTableAndUid: array<string, array<int, string>>,
     *     targetCardByTableAndUid: array<string, array<int, string>>,
     * } $index
     * @return array{
     *     links: list<array{0: string, 1: string, 2: string}>,
     *     relationCountByCard: array<string, int>,
     *     relatedByCard: array<string, list<array{label: string, titles: list<string>}>>,
     * }
     */
    private function assembleOutput(array $edges, array $index): array
    {
        $cardInfos = $index['cardInfos'];
        $tableTitles = $index['tableTitles'];
        $tableOrder = $index['tableOrder'];

        /** @var array<string, string> $fieldLabelCache */
        $fieldLabelCache = [];
        /** @var array<string, string> $usedByLabelCache */
        $usedByLabelCache = [];
        /** @var list<array{0: string, 1: string, 2: string}> $links */
        $links = [];
        /** @var array<string, array<string, true>> $neighborsByCard */
        $neighborsByCard = [];
        /** @var array<string, array<string, array<string, string>>> $outgoingByCard */
        $outgoingByCard = [];
        /** @var array<string, array<string, array<string, string>>> $incomingByCard */
        $incomingByCard = [];

        foreach ($edges as $edge) {
            $fromCardId = $edge['fromCardId'];
            $toCardId = $edge['toCardId'];
            $fromTable = $edge['fromTable'];
            $fromField = $edge['fromField'];

            $fieldCacheKey = $fromTable . "\0" . $fromField;
            if (!isset($fieldLabelCache[$fieldCacheKey])) {
                $fieldLabelCache[$fieldCacheKey] = $this->resolveFieldLabel($fromTable, $fromField);
            }
            $fieldLabel = $fieldLabelCache[$fieldCacheKey];

            $links[] = [$fromCardId, $toCardId, $fieldLabel];

            $neighborsByCard[$fromCardId][$toCardId] = true;
            $neighborsByCard[$toCardId][$fromCardId] = true;

            $outgoingByCard[$fromCardId][$fieldLabel][$toCardId] = $cardInfos[$toCardId]['title'];
            $incomingByCard[$toCardId][$fromTable][$fromCardId] = $cardInfos[$fromCardId]['title'];
        }

        $relationCountByCard = [];
        $relatedByCard = [];
        foreach (array_keys($cardInfos) as $cardId) {
            $relationCountByCard[$cardId] = count($neighborsByCard[$cardId] ?? []);

            $related = [];
            foreach ($outgoingByCard[$cardId] ?? [] as $label => $targetsByCardId) {
                $related[] = [
                    'label' => $label,
                    'titles' => array_values($targetsByCardId),
                ];
            }

            $incomingForCard = $incomingByCard[$cardId] ?? [];
            uksort(
                $incomingForCard,
                static fn(string $leftTable, string $rightTable): int => ($tableOrder[$leftTable] ?? PHP_INT_MAX) <=> ($tableOrder[$rightTable] ?? PHP_INT_MAX),
            );
            foreach ($incomingForCard as $fromTable => $sourcesByCardId) {
                if (!isset($usedByLabelCache[$fromTable])) {
                    $usedByLabelCache[$fromTable] = $this->formatUsedByLabel($tableTitles[$fromTable] ?? $fromTable);
                }
                $related[] = [
                    'label' => $usedByLabelCache[$fromTable],
                    'titles' => array_values($sourcesByCardId),
                ];
            }

            $relatedByCard[$cardId] = $related;
        }

        return [
            'links' => $links,
            'relationCountByCard' => $relationCountByCard,
            'relatedByCard' => $relatedByCard,
        ];
    }

    /**
     * Find all fields of `$foreignTable` that declare an opposite-side MM
     * relation pointing to `$localTable.$localField`.
     *
     * @return list<string>
     */
    private function findOppositeMmFields(string $foreignTable, string $localTable, string $localField): array
    {
        if (!$this->tcaSchemaFactory->has($foreignTable)) {
            return [];
        }

        $candidates = [];
        $schema = $this->tcaSchemaFactory->get($foreignTable);
        foreach ($schema->getFields() as $field) {
            $config = $field->getConfiguration();
            $mmTable = is_string($config['MM'] ?? null) ? trim($config['MM']) : '';
            $mmOppositeField = is_string($config['MM_opposite_field'] ?? null) ? trim($config['MM_opposite_field']) : '';
            if ($mmTable === '' || $mmOppositeField !== $localField) {
                continue;
            }
            if ($this->resolveOppositeMmTargetTable($field, $config) !== $localTable) {
                continue;
            }
            if (!$this->isMatchingLocalMmField($localTable, $localField, $mmTable)) {
                continue;
            }
            $candidates[] = $field->getName();
        }

        return $candidates;
    }

    /**
     * @param array<string, mixed> $config
     */
    private function resolveOppositeMmTargetTable(FieldTypeInterface $field, array $config): string
    {
        $tableList = $field->getType() === 'group'
            ? (is_string($config['allowed'] ?? null) ? $config['allowed'] : '')
            : (is_string($config['foreign_table'] ?? null) ? $config['foreign_table'] : '');
        $tables = GeneralUtility::trimExplode(',', $tableList, true);

        return $tables[0] ?? '';
    }

    private function isMatchingLocalMmField(string $localTable, string $localField, string $mmTable): bool
    {
        if (!$this->tcaSchemaFactory->has($localTable)) {
            return false;
        }
        $localSchema = $this->tcaSchemaFactory->get($localTable);
        if (!$localSchema->hasField($localField)) {
            return false;
        }
        $localConfig = $localSchema->getField($localField)->getConfiguration();
        $localMmTable = is_string($localConfig['MM'] ?? null) ? trim($localConfig['MM']) : '';
        $localOppositeField = is_string($localConfig['MM_opposite_field'] ?? null) ? trim($localConfig['MM_opposite_field']) : '';

        return $localMmTable === $mmTable && $localOppositeField === '';
    }

    /**
     * Mirror TYPO3's RelationHandler multi-table MM check when `tablenames` is
     * not explicitly listed in `MM_match_fields`.
     *
     * @return array{0: bool, 1: bool} [requiresTablenames, allowEmptyTablenames]
     */
    private function resolveMultiTableTablenamesRequirement(string $localTable, string $localField, string $foreignTable): array
    {
        if (!$this->tcaSchemaFactory->has($localTable)) {
            return [false, false];
        }
        $localSchema = $this->tcaSchemaFactory->get($localTable);
        if (!$localSchema->hasField($localField)) {
            return [false, false];
        }
        $field = $localSchema->getField($localField);
        if (!$field instanceof GroupFieldType) {
            return [false, false];
        }
        $allowedTables = $field->getAllowedSchemaNames();
        if (!$field->allowsAllSchemata() && count($allowedTables) <= 1) {
            return [false, false];
        }

        return [true, ($allowedTables[0] ?? '') === $foreignTable];
    }

    private function isExcludedRelationField(string $table, string $field): bool
    {
        if ($field === 't3_origuid') {
            return true;
        }

        if ($this->tcaSchemaFactory->has($table)) {
            $schema = $this->tcaSchemaFactory->get($table);
            if ($schema->isLanguageAware()) {
                try {
                    $languageCapability = $schema->getCapability(TcaSchemaCapability::Language);
                    if ($languageCapability instanceof LanguageAwareSchemaCapability) {
                        if ($languageCapability->getTranslationOriginPointerField()->getName() === $field) {
                            return true;
                        }
                        $sourceField = $languageCapability->getTranslationSourceField();
                        if ($sourceField !== null && $sourceField->getName() === $field) {
                            return true;
                        }
                    }
                } catch (UndefinedFieldException) {
                }
            }

            if ($schema->hasCapability(TcaSchemaCapability::AncestorReferenceField)) {
                try {
                    $ancestorCapability = $schema->getCapability(TcaSchemaCapability::AncestorReferenceField);
                    if ($ancestorCapability instanceof FieldCapability && $ancestorCapability->getFieldName() === $field) {
                        return true;
                    }
                } catch (UndefinedFieldException) {
                }
            }
        }

        $ctrl = $this->tcaConfigurationService->getTcaForTable($table)['ctrl'];
        foreach (['transOrigPointerField', 'translationSource', 'origUid'] as $ctrlKey) {
            if (is_string($ctrl[$ctrlKey] ?? null) && $ctrl[$ctrlKey] === $field) {
                return true;
            }
        }

        return false;
    }

    private function hasCurrentTcaField(string $table, string $field): bool
    {
        if ($this->tcaSchemaFactory->has($table)) {
            return $this->tcaSchemaFactory->get($table)->hasField($field);
        }

        $columns = $this->tcaConfigurationService->getTcaForTable($table)['columns'];

        return isset($columns[$field]) && is_array($columns[$field]);
    }

    private function matchesLocalMmFieldName(string $table, string $field, string $refField): bool
    {
        $config = null;
        if ($this->tcaSchemaFactory->has($table)) {
            $schema = $this->tcaSchemaFactory->get($table);
            if ($schema->hasField($field)) {
                $config = $schema->getField($field)->getConfiguration();
            }
        } else {
            $columns = $this->tcaConfigurationService->getTcaForTable($table)['columns'];
            $columnConfig = $columns[$field]['config'] ?? null;
            if (is_array($columnConfig)) {
                $config = $columnConfig;
            }
        }

        if (!is_array($config)) {
            return false;
        }

        $mmTable = is_string($config['MM'] ?? null) ? trim($config['MM']) : '';
        if ($mmTable === '') {
            return false;
        }

        $mmMatchFields = $config['MM_match_fields'] ?? null;
        if (!is_array($mmMatchFields)) {
            return false;
        }

        $configuredFieldName = $mmMatchFields['fieldname'] ?? null;

        return is_string($configuredFieldName) && $configuredFieldName === $refField;
    }

    private function canUserReadField(string $table, string $field, ?BackendUserAuthentication $backendUser): bool
    {
        if (!$backendUser instanceof BackendUserAuthentication) {
            return false;
        }

        return $this->fieldPermissionService->canUserReadField($table, $field, $backendUser);
    }

    private function resolveFieldLabel(string $table, string $field): string
    {
        if ($this->tcaSchemaFactory->has($table)) {
            $schema = $this->tcaSchemaFactory->get($table);
            if ($schema->hasField($field)) {
                $rawLabel = $schema->getField($field)->getLabel();
                if ($rawLabel !== '' && $rawLabel !== $field) {
                    $translated = $this->tcaConfigurationService->translateTcaLabel($rawLabel);
                    if ($translated !== '') {
                        return $this->normalizeFieldLabel($translated, $field);
                    }
                }
            }
        }

        $tca = $this->tcaConfigurationService->getTcaForTable($table);
        $label = $this->tcaConfigurationService->getFieldLabel($field, $tca['columns'], $tca['ctrl']);

        return $this->normalizeFieldLabel($label, $field);
    }

    private function normalizeFieldLabel(string $label, string $fallback): string
    {
        $trimmed = trim(rtrim($label, ':'));

        return $trimmed !== '' ? $trimmed : $fallback;
    }

    private function resolveCardTitle(string $rawTitle, string $cardId): string
    {
        $trimmed = trim($rawTitle);
        if ($trimmed !== '') {
            return $trimmed;
        }

        $languageService = $this->getLanguageService();
        if ($languageService instanceof LanguageService) {
            $noTitle = trim($languageService->sL('core.core:labels.no_title'));
            if ($noTitle !== '' && $noTitle !== 'core.core:labels.no_title') {
                return $noTitle;
            }
        }

        return $cardId;
    }

    private function formatUsedByLabel(string $tableTitle): string
    {
        $languageService = $this->getLanguageService();
        if ($languageService instanceof LanguageService) {
            $translated = $languageService->translate('relation.usedBy', 'records_list_types.messages', ['table' => $tableTitle]);
            if (is_string($translated) && $translated !== '') {
                return $translated;
            }
            if ($translated instanceof \Stringable && (string)$translated !== '') {
                return (string)$translated;
            }
        }

        return $tableTitle;
    }

    /**
     * @param array<string, array{cardId: string, table: string, title: string, order: int}> $cardInfos
     * @return array{
     *     links: list<array{0: string, 1: string, 2: string}>,
     *     relationCountByCard: array<string, int>,
     *     relatedByCard: array<string, list<array{label: string, titles: list<string>}>>,
     * }
     */
    private function emptyGraph(array $cardInfos): array
    {
        $counts = [];
        $related = [];
        foreach (array_keys($cardInfos) as $cardId) {
            $counts[$cardId] = 0;
            $related[$cardId] = [];
        }

        return [
            'links' => [],
            'relationCountByCard' => $counts,
            'relatedByCard' => $related,
        ];
    }

    private function getCurrentWorkspaceId(): int
    {
        $workspaceId = $this->context->getPropertyFromAspect('workspace', 'id', 0);

        return is_numeric($workspaceId) ? max(0, (int)$workspaceId) : 0;
    }

    private function getBackendUser(): ?BackendUserAuthentication
    {
        $user = $GLOBALS['BE_USER'] ?? null;

        return $user instanceof BackendUserAuthentication ? $user : null;
    }

    private function getLanguageService(): ?LanguageService
    {
        $lang = $GLOBALS['LANG'] ?? null;

        return $lang instanceof LanguageService ? $lang : null;
    }
}
