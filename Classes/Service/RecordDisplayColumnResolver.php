<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Service;

use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\SingletonInterface;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Resolves which TCA fields to show in grid, compact, and teaser views,
 * restricted to fields the current backend user may read.
 */
final readonly class RecordDisplayColumnResolver implements SingletonInterface
{
    /** @var list<string> */
    private const array DATE_FIELD_CANDIDATES = ['datetime', 'date', 'starttime'];

    /** @var list<string> */
    private const array TEASER_FIELD_CANDIDATES = ['teaser', 'abstract', 'description', 'bodytext', 'short'];

    public function __construct(
        private TcaTableConfigurationService $tcaConfigurationService,
        private RecordFieldPermissionService $fieldPermissionService,
    ) {}

    /**
     * @param array<string, mixed> $modTsConfig
     * @return array<int, array{field: string, label: string, type: string, isLabelField: bool}>
     */
    public function getDisplayColumns(string $tableName, array $modTsConfig): array
    {
        $backendUser = $this->getBackendUser();
        if (!$backendUser instanceof BackendUserAuthentication || !$this->fieldPermissionService->canUserReadTable($tableName, $backendUser)) {
            return [];
        }

        $columns = [];
        $seenFields = [];
        $tcaForTable = $this->tcaConfigurationService->getTcaForTable($tableName);
        $ctrl = $tcaForTable['ctrl'];
        $tcaColumns = $tcaForTable['columns'];

        $labelVal = $ctrl['label'] ?? 'uid';
        $labelField = is_string($labelVal) ? $labelVal : 'uid';

        $displayFields = $backendUser->getModuleData('list/displayFields');
        $displayFieldsArray = is_array($displayFields) ? $displayFields : [];
        $userSelectedFields = is_array($displayFieldsArray[$tableName] ?? null) ? $displayFieldsArray[$tableName] : [];

        if ($userSelectedFields !== []) {
            $fieldList = $userSelectedFields;
        } else {
            $modTableConfig = is_array($modTsConfig['table'] ?? null) ? $modTsConfig['table'] : [];
            $tableConfigArr = is_array($modTableConfig[$tableName] ?? null) ? $modTableConfig[$tableName] : [];
            $showFieldsVal = $tableConfigArr['showFields'] ?? '';
            $showFields = is_string($showFieldsVal) ? $showFieldsVal : '';

            if ($showFields !== '') {
                $fieldList = GeneralUtility::trimExplode(',', $showFields, true);
            } else {
                $searchFieldsVal = $ctrl['searchFields'] ?? '';
                $searchFields = is_string($searchFieldsVal) ? $searchFieldsVal : '';
                if ($searchFields !== '') {
                    $fieldList = GeneralUtility::trimExplode(',', $searchFields, true);
                } else {
                    $fieldList = [$labelField];
                }
            }
        }

        if (!in_array($labelField, $fieldList, true)) {
            array_unshift($fieldList, $labelField);
        }

        $skipFields = [
            't3ver_oid', 't3ver_wsid', 't3ver_state', 't3ver_stage',
            'l10n_parent', 'l10n_source', 'l10n_diffsource', 'l10n_state',
            'sys_language_uid',
        ];
        $coreSystemFields = ['uid', 'pid'];
        $enableColumns = is_array($ctrl['enablecolumns'] ?? null) ? $ctrl['enablecolumns'] : [];
        $validNonTcaFields = array_filter([
            ...$coreSystemFields,
            $enableColumns['disabled'] ?? null,
            $ctrl['sortby'] ?? null,
            $ctrl['crdate'] ?? null,
            $ctrl['tstamp'] ?? null,
        ], static fn(mixed $v): bool => is_string($v) && $v !== '');

        foreach ($fieldList as $rawField) {
            $field = is_string($rawField) ? trim($rawField) : '';
            if ($field === '' || isset($seenFields[$field]) || in_array($field, $skipFields, true)) {
                continue;
            }

            if (!isset($tcaColumns[$field]) && !in_array($field, $validNonTcaFields, true)) {
                continue;
            }

            $isLabelField = ($field === $labelField);
            if (!$isLabelField && !$this->canDisplayField($tableName, $field, $backendUser)) {
                continue;
            }

            $seenFields[$field] = true;
            $columns[] = [
                'field' => $field,
                'label' => $this->tcaConfigurationService->getFieldLabel($field, $tcaColumns, $ctrl),
                'type' => $this->tcaConfigurationService->getFieldType($field, $tcaColumns, $ctrl),
                'isLabelField' => $isLabelField,
            ];
        }

        return $columns;
    }

    /**
     * @param array<int, string> $fieldNames
     * @param string|null $descriptionField mod.web_list.gridView.table.<table>.descriptionField;
     *        the special column "teaser" resolves to it when the user may see that field
     * @return array<int, array{field: string, label: string, type: string, isLabelField: bool}>
     */
    public function getSpecificDisplayColumns(string $tableName, array $fieldNames, ?string $descriptionField = null): array
    {
        $backendUser = $this->getBackendUser();
        if (!$backendUser instanceof BackendUserAuthentication || !$this->fieldPermissionService->canUserReadTable($tableName, $backendUser)) {
            return [];
        }

        $columns = [];
        $seenFields = [];
        $tcaForTable = $this->tcaConfigurationService->getTcaForTable($tableName);
        $ctrl = $tcaForTable['ctrl'];
        $tcaColumns = $tcaForTable['columns'];
        $labelVal = $ctrl['label'] ?? 'uid';
        $labelField = is_string($labelVal) ? $labelVal : 'uid';
        $validSystemFields = ['uid', 'pid', $ctrl['crdate'] ?? '', $ctrl['tstamp'] ?? ''];

        foreach ($fieldNames as $requestedField) {
            $requestedField = trim($requestedField);
            if ($requestedField === '') {
                continue;
            }

            $isAlias = false;
            if ($requestedField === 'label') {
                $field = $labelField;
                $isAlias = true;
            } elseif ($requestedField === 'datetime' || $requestedField === 'date') {
                $resolvedDate = $this->resolveFirstReadableDateField($tableName, $tcaColumns, $ctrl, $backendUser);
                if ($resolvedDate === null) {
                    continue;
                }
                $field = $resolvedDate;
                $isAlias = true;
            } elseif ($requestedField === 'teaser') {
                $resolvedTeaser = $this->resolveFirstReadableTeaserField($tableName, $tcaColumns, $labelField, $backendUser, $descriptionField);
                if ($resolvedTeaser === null) {
                    continue;
                }
                $field = $resolvedTeaser;
                $isAlias = true;
            } else {
                $field = $requestedField;
            }

            if (isset($seenFields[$field])) {
                continue;
            }

            if (!isset($tcaColumns[$field]) && !in_array($field, $validSystemFields, true)) {
                continue;
            }

            $isLabelField = ($field === $labelField);
            if (!$isLabelField && !$isAlias && !$this->canDisplayField($tableName, $field, $backendUser)) {
                continue;
            }

            $seenFields[$field] = true;
            $columns[] = [
                'field' => $field,
                'label' => $this->tcaConfigurationService->getFieldLabel($field, $tcaColumns, $ctrl),
                'type' => $this->tcaConfigurationService->getFieldType($field, $tcaColumns, $ctrl),
                'isLabelField' => $isLabelField,
            ];
        }

        return $columns;
    }

    /**
     * @return array<int, array{field: string, label: string, type: string, isLabelField: bool}>
     */
    public function getTeaserDisplayColumns(string $tableName, ?string $descriptionField = null): array
    {
        $backendUser = $this->getBackendUser();
        if (!$backendUser instanceof BackendUserAuthentication || !$this->fieldPermissionService->canUserReadTable($tableName, $backendUser)) {
            return [];
        }

        $columns = [];
        $tcaForTable = $this->tcaConfigurationService->getTcaForTable($tableName);
        $ctrl = $tcaForTable['ctrl'];
        $tcaColumns = $tcaForTable['columns'];

        $labelVal = $ctrl['label'] ?? 'uid';
        $labelField = is_string($labelVal) ? $labelVal : 'uid';
        if (isset($tcaColumns[$labelField])) {
            $columns[] = [
                'field' => $labelField,
                'label' => $this->tcaConfigurationService->getFieldLabel($labelField, $tcaColumns, $ctrl),
                'type' => 'text',
                'isLabelField' => true,
            ];
        }

        $dateField = $this->resolveFirstReadableDateField($tableName, $tcaColumns, $ctrl, $backendUser);
        if ($dateField !== null) {
            $columns[] = [
                'field' => $dateField,
                'label' => $this->tcaConfigurationService->getFieldLabel($dateField, $tcaColumns, $ctrl),
                'type' => 'datetime',
                'isLabelField' => false,
            ];
        }

        $teaserField = $this->resolveFirstReadableTeaserField($tableName, $tcaColumns, $labelField, $backendUser, $descriptionField);
        if ($teaserField !== null) {
            $columns[] = [
                'field' => $teaserField,
                'label' => $this->tcaConfigurationService->getFieldLabel($teaserField, $tcaColumns, $ctrl),
                'type' => 'text',
                'isLabelField' => false,
            ];
        }

        return $columns;
    }

    /**
     * @param array<string, array<string, mixed>> $tcaColumns
     * @param array<string, mixed> $ctrl
     */
    private function resolveFirstReadableDateField(
        string $tableName,
        array $tcaColumns,
        array $ctrl,
        BackendUserAuthentication $backendUser,
    ): ?string {
        foreach (self::DATE_FIELD_CANDIDATES as $candidate) {
            if (isset($tcaColumns[$candidate]) && $this->canDisplayField($tableName, $candidate, $backendUser)) {
                return $candidate;
            }
        }

        $crdateVal = $ctrl['crdate'] ?? '';
        if (is_string($crdateVal) && $crdateVal !== '' && $this->canDisplayField($tableName, $crdateVal, $backendUser)) {
            return $crdateVal;
        }

        return null;
    }

    /**
     * The configured description field first, then the usual teaser field names.
     *
     * @param array<string, array<string, mixed>> $tcaColumns
     */
    private function resolveFirstReadableTeaserField(
        string $tableName,
        array $tcaColumns,
        string $labelField,
        BackendUserAuthentication $backendUser,
        ?string $descriptionField,
    ): ?string {
        $candidates = self::TEASER_FIELD_CANDIDATES;
        $descriptionField = trim($descriptionField ?? '');
        if ($descriptionField !== '') {
            array_unshift($candidates, $descriptionField);
        }

        foreach ($candidates as $candidate) {
            if ($candidate !== $labelField
                && isset($tcaColumns[$candidate])
                && $this->canDisplayField($tableName, $candidate, $backendUser)
            ) {
                return $candidate;
            }
        }

        return null;
    }

    private function canDisplayField(string $tableName, string $field, BackendUserAuthentication $backendUser): bool
    {
        if ($this->fieldPermissionService->isCompositeOrInternalField($tableName, $field)) {
            return false;
        }

        if (!$this->fieldPermissionService->canUserReadField($tableName, $field, $backendUser)) {
            return false;
        }

        if (!$backendUser->isAdmin() && $this->fieldPermissionService->isNonDisplayableFieldType($tableName, $field)) {
            return false;
        }

        return true;
    }

    private function getBackendUser(): ?BackendUserAuthentication
    {
        $user = $GLOBALS['BE_USER'] ?? null;

        return $user instanceof BackendUserAuthentication ? $user : null;
    }
}
