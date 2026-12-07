<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Service\Canvas;

use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Schema\Capability\FieldCapability;
use TYPO3\CMS\Core\Schema\Capability\TcaSchemaCapability;
use TYPO3\CMS\Core\Schema\Exception\UndefinedFieldException;
use TYPO3\CMS\Core\Schema\TcaSchema;
use TYPO3\CMS\Core\Schema\TcaSchemaFactory;
use TYPO3\CMS\Core\SingletonInterface;
use Webconsulting\RecordsListTypes\Service\RecordFieldPermissionService;
use Webconsulting\RecordsListTypes\Service\RecordSortingService;
use Webconsulting\RecordsListTypes\Utility\ArrayUtility;

/**
 * Transforms controller `tableData` entries into Canvas zone payloads with
 * stable card identities, visibility states, search text, and state summaries.
 */
final readonly class CanvasZoneBuilder implements SingletonInterface
{
    public const string STATE_VISIBLE = 'visible';
    public const string STATE_HIDDEN = 'hidden';
    public const string STATE_SCHEDULED = 'scheduled';
    public const string STATE_EXPIRED = 'expired';

    public function __construct(
        private TcaSchemaFactory $tcaSchemaFactory,
        private Context $context,
        private RecordSortingService $recordSortingService,
        private RecordFieldPermissionService $fieldPermissionService,
    ) {}

    /**
     * Build one Canvas zone entry from a `tableData` item without mutating the
     * original `tableData` entry stored under `table`.
     *
     * @param array<string, mixed> $tableEntry
     * @return array{
     *     id: string,
     *     tableName: string,
     *     title: string,
     *     table: array<string, mixed>,
     *     records: list<array<string, mixed>>,
     *     shownCount: int,
     *     totalCount: int,
     *     hasMore: bool,
     *     moreCount: int,
     *     moreUrl: string,
     *     stateSummary: array{visible: int, hidden: int, scheduled: int, expired: int, workspace: int},
     *     filterUrl: string,
     *     filters: array<string, mixed>,
     * }
     */
    public function buildZone(
        array $tableEntry,
        bool $isSingleTable,
        bool $disableSingleTableView,
        string $filterUrl = '',
        int $activeFilterCount = 0,
    ): array {
        $tableName = ArrayUtility::stringValue($tableEntry['tableName'] ?? null);
        $title = ArrayUtility::stringValue($tableEntry['tableLabel'] ?? null);
        if ($title === '') {
            $title = $tableName;
        }

        $enableFields = $this->resolveEnableFields($tableName);
        $now = $this->getCurrentTimestamp();

        $rawRecords = is_array($tableEntry['records'] ?? null) ? $tableEntry['records'] : [];
        $records = [];
        foreach ($rawRecords as $record) {
            if (!is_array($record)) {
                continue;
            }
            $records[] = $this->enrichRecord(
                $tableName,
                ArrayUtility::stringKeyArray($record),
                $enableFields,
                $now,
            );
        }

        $shownCount = count($records);
        $totalCount = max(0, ArrayUtility::intValue($tableEntry['recordCount'] ?? null, $shownCount));
        $hasMore = !$isSingleTable && $totalCount > $shownCount;
        $moreCount = max(0, $totalCount - $shownCount);

        $singleTableUrl = ArrayUtility::stringValue($tableEntry['singleTableUrl'] ?? null);
        $moreUrl = ($hasMore && !$disableSingleTableView) ? $singleTableUrl : '';

        $filters = is_array($tableEntry['filters'] ?? null)
            ? ArrayUtility::stringKeyArray($tableEntry['filters'])
            : [];
        $filterItems = is_array($filters['items'] ?? null) ? $filters['items'] : [];
        $filters['activeCount'] = max(0, $activeFilterCount);

        $resolvedFilterUrl = (!$disableSingleTableView && $filterItems !== []) ? $filterUrl : '';

        return [
            'id' => $tableName,
            'tableName' => $tableName,
            'title' => $title,
            'table' => $tableEntry,
            'records' => $records,
            'shownCount' => $shownCount,
            'totalCount' => $totalCount,
            'hasMore' => $hasMore,
            'moreCount' => $moreCount,
            'moreUrl' => $moreUrl,
            'stateSummary' => $this->buildStateSummary($records),
            'filterUrl' => $resolvedFilterUrl,
            'filters' => $filters,
        ];
    }

    /**
     * Derive `state` and `stateWhenShown` for a raw record row using the
     * table's TCA enable-column capabilities and the Context `date` aspect.
     *
     * @param array<string, mixed> $rawRecord
     * @return array{state: string, stateWhenShown: string}
     */
    public function resolveRecordStates(string $tableName, array $rawRecord): array
    {
        return $this->evaluateStates(
            $rawRecord,
            $this->resolveEnableFields($tableName),
            $this->getCurrentTimestamp(),
        );
    }

    /**
     * Count records by state and workspace modification flag.
     *
     * @param array<int, array<string, mixed>> $records
     * @return array{visible: int, hidden: int, scheduled: int, expired: int, workspace: int}
     */
    public function buildStateSummary(array $records): array
    {
        $summary = [
            self::STATE_VISIBLE => 0,
            self::STATE_HIDDEN => 0,
            self::STATE_SCHEDULED => 0,
            self::STATE_EXPIRED => 0,
            'workspace' => 0,
        ];

        foreach ($records as $record) {
            $state = ArrayUtility::stringValue($record['state'] ?? null);
            switch ($state) {
                case self::STATE_VISIBLE:
                    $summary[self::STATE_VISIBLE]++;
                    break;
                case self::STATE_HIDDEN:
                    $summary[self::STATE_HIDDEN]++;
                    break;
                case self::STATE_SCHEDULED:
                    $summary[self::STATE_SCHEDULED]++;
                    break;
                case self::STATE_EXPIRED:
                    $summary[self::STATE_EXPIRED]++;
                    break;
            }

            if (($record['workspaceState'] ?? null) !== null) {
                $summary['workspace']++;
            }
        }

        return $summary;
    }

    /**
     * @param array<string, mixed> $record
     * @param array{disabled: ?string, startTime: ?string, endTime: ?string} $enableFields
     * @return array<string, mixed>
     */
    private function enrichRecord(
        string $tableName,
        array $record,
        array $enableFields,
        int $now,
    ): array {
        $rawRecord = is_array($record['rawRecord'] ?? null)
            ? ArrayUtility::stringKeyArray($record['rawRecord'])
            : [];
        $uid = ArrayUtility::intValue($record['uid'] ?? ($rawRecord['uid'] ?? null));
        $identityUid = $this->recordSortingService->getWorkspaceRecordIdentity($rawRecord, $uid);
        $states = $this->resolveStatesForRecord($record, $rawRecord, $enableFields, $now);

        $record['cardId'] = $tableName . ':' . $identityUid;
        $record['state'] = $states['state'];
        $record['stateWhenShown'] = $states['stateWhenShown'];
        $record['searchText'] = $this->buildSearchText($tableName, $record, $uid, $identityUid);
        $record['relationCount'] = 0;
        $record['related'] = [];

        return $record;
    }

    /**
     * Prefer pre-computed boolean visibility flags (calculated from the full
     * row before rawRecord sanitation so non-admin editors still see hidden,
     * scheduled and expired states without leaking raw exclude columns).
     *
     * @param array<string, mixed> $record
     * @param array<string, mixed> $rawRecord
     * @param array{disabled: ?string, startTime: ?string, endTime: ?string} $enableFields
     * @return array{state: string, stateWhenShown: string}
     */
    private function resolveStatesForRecord(
        array $record,
        array $rawRecord,
        array $enableFields,
        int $now,
    ): array {
        if (is_bool($record['hidden'] ?? null)
            && is_bool($record['scheduled'] ?? null)
            && is_bool($record['expired'] ?? null)
        ) {
            $stateWhenShown = $record['scheduled']
                ? self::STATE_SCHEDULED
                : ($record['expired'] ? self::STATE_EXPIRED : self::STATE_VISIBLE);

            return [
                'state' => $record['hidden'] ? self::STATE_HIDDEN : $stateWhenShown,
                'stateWhenShown' => $stateWhenShown,
            ];
        }

        return $this->evaluateStates($rawRecord, $enableFields, $now);
    }

    /**
     * @param array<string, mixed> $rawRecord
     * @param array{disabled: ?string, startTime: ?string, endTime: ?string} $enableFields
     * @return array{state: string, stateWhenShown: string}
     */
    private function evaluateStates(array $rawRecord, array $enableFields, int $now): array
    {
        $disabledField = $enableFields['disabled'];
        $startTimeField = $enableFields['startTime'];
        $endTimeField = $enableFields['endTime'];

        $isDisabled = $disabledField !== null && (bool)($rawRecord[$disabledField] ?? false);
        $startTime = $startTimeField !== null ? $this->parseTimestamp($rawRecord[$startTimeField] ?? null) : 0;
        $endTime = $endTimeField !== null ? $this->parseTimestamp($rawRecord[$endTimeField] ?? null) : 0;

        if ($startTime > $now) {
            $stateWhenShown = self::STATE_SCHEDULED;
        } elseif ($endTime > 0 && $endTime <= $now) {
            $stateWhenShown = self::STATE_EXPIRED;
        } else {
            $stateWhenShown = self::STATE_VISIBLE;
        }

        return [
            'state' => $isDisabled ? self::STATE_HIDDEN : $stateWhenShown,
            'stateWhenShown' => $stateWhenShown,
        ];
    }

    /**
     * @return array{disabled: ?string, startTime: ?string, endTime: ?string}
     */
    private function resolveEnableFields(string $tableName): array
    {
        if ($tableName === '' || !$this->tcaSchemaFactory->has($tableName)) {
            return [
                'disabled' => null,
                'startTime' => null,
                'endTime' => null,
            ];
        }

        $schema = $this->tcaSchemaFactory->get($tableName);

        return [
            'disabled' => $this->resolveFieldCapability($schema, TcaSchemaCapability::RestrictionDisabledField),
            'startTime' => $this->resolveFieldCapability($schema, TcaSchemaCapability::RestrictionStartTime),
            'endTime' => $this->resolveFieldCapability($schema, TcaSchemaCapability::RestrictionEndTime),
        ];
    }

    private function resolveFieldCapability(TcaSchema $schema, TcaSchemaCapability $capability): ?string
    {
        if (!$schema->hasCapability($capability)) {
            return null;
        }

        try {
            $resolved = $schema->getCapability($capability);
        } catch (UndefinedFieldException) {
            return null;
        }

        if (!$resolved instanceof FieldCapability) {
            return null;
        }

        $fieldName = $resolved->getFieldName();

        return $fieldName !== '' ? $fieldName : null;
    }

    /**
     * @param array<string, mixed> $record
     */
    private function buildSearchText(string $tableName, array $record, int $uid, string $identityUid): string
    {
        $parts = [];

        $title = ArrayUtility::stringValue($record['title'] ?? null);
        if ($title !== '') {
            $parts[] = $title;
        }

        $displayValues = is_array($record['displayValues'] ?? null) ? $record['displayValues'] : [];
        foreach ($displayValues as $key => $displayValue) {
            if (!is_array($displayValue)) {
                continue;
            }
            $isLabelField = (bool)($displayValue['isLabelField'] ?? false);
            $fieldName = ArrayUtility::stringValue($displayValue['field'] ?? (is_string($key) ? $key : null));
            if ($tableName !== '' && $fieldName !== '') {
                if ($this->fieldPermissionService->isPasswordField($tableName, $fieldName)) {
                    continue;
                }
                if (!$isLabelField && !$this->fieldPermissionService->canUserReadField($tableName, $fieldName)) {
                    continue;
                }
            }
            $formatted = ArrayUtility::stringValue($displayValue['formatted'] ?? null);
            if ($formatted !== '') {
                $parts[] = $formatted;
            }
        }

        if ($uid > 0) {
            $parts[] = (string)$uid;
        }
        if ($identityUid !== '' && $identityUid !== '0' && $identityUid !== (string)$uid) {
            $parts[] = $identityUid;
        }

        $stripped = strip_tags(implode(' ', $parts));
        $normalized = preg_replace('/\s+/u', ' ', $stripped) ?? $stripped;

        return mb_strtolower(trim($normalized), 'UTF-8');
    }

    private function parseTimestamp(mixed $value): int
    {
        if ($value === null || $value === '' || $value === false) {
            return 0;
        }
        if (is_int($value)) {
            return max(0, $value);
        }
        if (is_numeric($value)) {
            return max(0, (int)$value);
        }
        if (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed === '' || str_starts_with($trimmed, '0000-00-00')) {
                return 0;
            }
            $parsed = strtotime($trimmed);

            return ($parsed !== false && $parsed > 0) ? $parsed : 0;
        }

        return 0;
    }

    private function getCurrentTimestamp(): int
    {
        $timestamp = $this->context->getPropertyFromAspect('date', 'timestamp', time());

        return is_numeric($timestamp) ? (int)$timestamp : time();
    }
}
