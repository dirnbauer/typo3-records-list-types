<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Service;

use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Schema\Capability\LanguageAwareSchemaCapability;
use TYPO3\CMS\Core\Schema\Capability\TcaSchemaCapability;
use TYPO3\CMS\Core\Schema\Field\FlexFormFieldType;
use TYPO3\CMS\Core\Schema\Field\NoneFieldType;
use TYPO3\CMS\Core\Schema\Field\PassthroughFieldType;
use TYPO3\CMS\Core\Schema\Field\PasswordFieldType;
use TYPO3\CMS\Core\Schema\TcaSchemaFactory;
use TYPO3\CMS\Core\SingletonInterface;
use Webconsulting\RecordsListTypes\Utility\ArrayUtility;

/**
 * Shared table- and field-level read permission check for all views, filters,
 * sorting controls, and relation graphs in this extension.
 *
 * Rules:
 * - No authenticated backend user: fail closed (false).
 * - Administrators: full read access to every table and field.
 * - Non-admins: must have `tables_select` for the table, and for exclude fields
 *   must additionally have `non_exclude_fields` for `<table>:<field>`.
 */
final readonly class RecordFieldPermissionService implements SingletonInterface
{
    /**
     * TYPO3 system/versioning columns that may be present in a raw database row
     * without an explicit TCA `columns` entry.
     */
    private const array STRUCTURAL_SYSTEM_FIELDS = [
        'uid',
        'pid',
        'deleted',
        'sorting',
        't3ver_oid',
        't3ver_wsid',
        't3ver_state',
        't3ver_stage',
        't3ver_count',
        '_ORIG_uid',
        '_ORIG_pid',
    ];

    public function __construct(
        private TcaSchemaFactory $tcaSchemaFactory,
        private TcaTableConfigurationService $tcaConfigurationService,
    ) {}

    public function canUserReadTable(string $table, ?BackendUserAuthentication $backendUser = null): bool
    {
        $resolvedUser = $backendUser ?? $this->getBackendUser();
        if (!$resolvedUser instanceof BackendUserAuthentication) {
            return false;
        }
        if ($resolvedUser->isAdmin()) {
            return true;
        }

        return $resolvedUser->check('tables_select', $table);
    }

    public function canUserReadField(
        string $table,
        string $field,
        ?BackendUserAuthentication $backendUser = null,
    ): bool {
        $resolvedUser = $backendUser ?? $this->getBackendUser();
        if (!$resolvedUser instanceof BackendUserAuthentication) {
            return false;
        }
        if ($resolvedUser->isAdmin()) {
            return true;
        }
        if (!$resolvedUser->check('tables_select', $table)) {
            return false;
        }
        if ($this->isExcludeField($table, $field)) {
            return $resolvedUser->check('non_exclude_fields', $table . ':' . $field);
        }

        return true;
    }

    public function isExcludeField(string $table, string $field): bool
    {
        if ($this->tcaSchemaFactory->has($table)) {
            try {
                $schema = $this->tcaSchemaFactory->get($table);
                if ($schema->hasField($field)) {
                    return $schema->getField($field)->supportsAccessControl();
                }
            } catch (\Throwable) {
            }
        }

        $columns = $this->tcaConfigurationService->getTcaForTable($table)['columns'];
        $column = is_array($columns[$field] ?? null) ? $columns[$field] : [];

        return (bool)($column['exclude'] ?? false);
    }

    public function isPasswordField(string $table, string $field): bool
    {
        if ($this->tcaSchemaFactory->has($table)) {
            try {
                $schema = $this->tcaSchemaFactory->get($table);
                if ($schema->hasField($field)) {
                    return $schema->getField($field) instanceof PasswordFieldType;
                }
            } catch (\Throwable) {
            }
        }

        $columns = $this->tcaConfigurationService->getTcaForTable($table)['columns'];
        $column = is_array($columns[$field] ?? null) ? $columns[$field] : [];
        $config = is_array($column['config'] ?? null) ? $column['config'] : [];

        return ($config['type'] ?? null) === 'password';
    }

    public function isNonDisplayableFieldType(string $table, string $field): bool
    {
        if ($this->isIdentityOrDateField($table, $field)) {
            return false;
        }

        if ($this->tcaSchemaFactory->has($table)) {
            try {
                $schema = $this->tcaSchemaFactory->get($table);
                if ($schema->hasField($field)) {
                    $schemaField = $schema->getField($field);

                    return $schemaField instanceof PassthroughFieldType || $schemaField instanceof NoneFieldType;
                }
            } catch (\Throwable) {
            }
        }

        $columns = $this->tcaConfigurationService->getTcaForTable($table)['columns'];
        $column = is_array($columns[$field] ?? null) ? $columns[$field] : [];
        $config = is_array($column['config'] ?? null) ? $column['config'] : [];

        return in_array($config['type'] ?? null, ['passthrough', 'none'], true);
    }

    public function isDiffSourceField(string $table, string $field): bool
    {
        if ($field === '') {
            return false;
        }
        if ($this->tcaSchemaFactory->has($table)) {
            try {
                $schema = $this->tcaSchemaFactory->get($table);
                if ($schema->isLanguageAware()) {
                    $languageCapability = $schema->getCapability(TcaSchemaCapability::Language);
                    if ($languageCapability instanceof LanguageAwareSchemaCapability
                        && $languageCapability->hasDiffSourceField()
                        && $languageCapability->getDiffSourceField()?->getName() === $field
                    ) {
                        return true;
                    }
                }
            } catch (\Throwable) {
            }
        }

        $ctrl = $this->tcaConfigurationService->getTcaForTable($table)['ctrl'];
        $diffSourceField = $ctrl['transOrigDiffSourceField'] ?? null;

        return is_string($diffSourceField) && $diffSourceField !== '' && $diffSourceField === $field;
    }

    public function isLocalizationStateField(string $table, string $field): bool
    {
        if ($field !== 'l10n_state') {
            return false;
        }
        if ($this->tcaSchemaFactory->has($table)) {
            try {
                if ($this->tcaSchemaFactory->get($table)->isLanguageAware()) {
                    return true;
                }
            } catch (\Throwable) {
            }
        }

        $ctrl = $this->tcaConfigurationService->getTcaForTable($table)['ctrl'];
        $languageField = $ctrl['languageField'] ?? null;

        return is_string($languageField) && $languageField !== '';
    }

    public function isFlexFormField(string $table, string $field): bool
    {
        if ($this->tcaSchemaFactory->has($table)) {
            try {
                $schema = $this->tcaSchemaFactory->get($table);
                if ($schema->hasField($field)) {
                    return $schema->getField($field) instanceof FlexFormFieldType;
                }
            } catch (\Throwable) {
            }
        }

        $columns = $this->tcaConfigurationService->getTcaForTable($table)['columns'];
        $column = is_array($columns[$field] ?? null) ? $columns[$field] : [];
        $config = is_array($column['config'] ?? null) ? $column['config'] : [];

        return ($config['type'] ?? null) === 'flex';
    }

    public function isNoneField(string $table, string $field): bool
    {
        if ($this->isIdentityOrDateField($table, $field)) {
            return false;
        }

        if ($this->tcaSchemaFactory->has($table)) {
            try {
                $schema = $this->tcaSchemaFactory->get($table);
                if ($schema->hasField($field)) {
                    return $schema->getField($field) instanceof NoneFieldType;
                }
            } catch (\Throwable) {
            }
        }

        $columns = $this->tcaConfigurationService->getTcaForTable($table)['columns'];
        $column = is_array($columns[$field] ?? null) ? $columns[$field] : [];
        $config = is_array($column['config'] ?? null) ? $column['config'] : [];

        return ($config['type'] ?? null) === 'none';
    }

    public function isSensitiveUserBlobField(string $table, string $field): bool
    {
        if ($table === 'be_users') {
            return in_array($field, ['mfa', 'uc', 'user_settings'], true);
        }
        if ($table === 'fe_users') {
            return in_array($field, ['mfa', 'uc'], true);
        }

        return false;
    }

    /**
     * Fields that embed serialized snapshots of other fields, nested sub-fields
     * with independent exclude/password rules, or internal security/state blobs.
     */
    public function isCompositeOrInternalField(string $table, string $field): bool
    {
        return $this->isDiffSourceField($table, $field)
            || $this->isLocalizationStateField($table, $field)
            || $this->isFlexFormField($table, $field)
            || $this->isSensitiveUserBlobField($table, $field)
            || $this->isNoneField($table, $field);
    }

    /**
     * The uid, the pid and the creation and change date of a record. Core shows
     * and sorts them for every user, whatever type their TCA column has: tables
     * often declare `crdate` and `tstamp` as `passthrough` only to map them.
     */
    public function isIdentityOrDateField(string $table, string $field): bool
    {
        if ($field === 'uid' || $field === 'pid') {
            return true;
        }

        $ctrl = $this->tcaConfigurationService->getTcaForTable($table)['ctrl'];
        foreach (['crdate', 'tstamp'] as $ctrlKey) {
            if (is_string($ctrl[$ctrlKey] ?? null) && $ctrl[$ctrlKey] !== '' && $ctrl[$ctrlKey] === $field) {
                return true;
            }
        }

        return false;
    }

    /**
     * A `passthrough` or `none` field carries data that no form shows; only
     * admins get to see it.
     */
    public function isWithheldByTypeFromUser(
        string $table,
        string $field,
        ?BackendUserAuthentication $backendUser = null,
    ): bool {
        $resolvedUser = $backendUser ?? $this->getBackendUser();
        if ($resolvedUser instanceof BackendUserAuthentication && $resolvedUser->isAdmin()) {
            return false;
        }

        return $this->isNonDisplayableFieldType($table, $field);
    }

    /**
     * Whether `$field` is a known TCA column or declared system/ctrl column for
     * `$table`. Database columns without any TCA definition (e.g. legacy token
     * or hash columns) are excluded so they never leak to custom templates.
     */
    public function isKnownTableField(string $table, string $field): bool
    {
        if (in_array($field, self::STRUCTURAL_SYSTEM_FIELDS, true)) {
            return true;
        }
        if ($this->tcaSchemaFactory->has($table)) {
            try {
                if ($this->tcaSchemaFactory->get($table)->hasField($field)) {
                    return true;
                }
            } catch (\Throwable) {
            }
        }

        $tca = $this->tcaConfigurationService->getTcaForTable($table);
        if (array_key_exists($field, $tca['columns'])) {
            return true;
        }

        $ctrl = $tca['ctrl'];
        foreach (['crdate', 'tstamp', 'sortby', 'delete', 'origUid', 'type', 'editlock', 'languageField', 'transOrigPointerField', 'translationSource', 'label'] as $ctrlKey) {
            $ctrlField = $ctrl[$ctrlKey] ?? null;
            if (is_string($ctrlField) && $ctrlField !== '' && $ctrlField === $field) {
                return true;
            }
        }
        if (is_string($ctrl['label_alt'] ?? null) && $ctrl['label_alt'] !== '') {
            foreach (explode(',', $ctrl['label_alt']) as $altField) {
                if (trim($altField) === $field) {
                    return true;
                }
            }
        }
        $enableColumns = is_array($ctrl['enablecolumns'] ?? null) ? $ctrl['enablecolumns'] : [];
        foreach ($enableColumns as $enableField) {
            if (is_string($enableField) && $enableField !== '' && $enableField === $field) {
                return true;
            }
        }

        return false;
    }

    /**
     * Strip unmapped non-TCA columns, unreadable exclude fields, password
     * hashes, and composite/internal fields (diff source, FlexForms,
     * localization state, user MFA/uc blobs) from a raw database row before
     * handing it to views or event listeners.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public function filterRawRecordForView(
        string $table,
        array $row,
        ?BackendUserAuthentication $backendUser = null,
    ): array {
        $resolvedUser = $backendUser ?? $this->getBackendUser();
        $isAdmin = $resolvedUser instanceof BackendUserAuthentication && $resolvedUser->isAdmin();

        $filtered = [];
        foreach ($row as $field => $value) {
            if (!$this->isKnownTableField($table, $field)) {
                continue;
            }
            if ($this->isPasswordField($table, $field)
                || $this->isCompositeOrInternalField($table, $field)
            ) {
                continue;
            }
            if (!$isAdmin && $this->isNonDisplayableFieldType($table, $field)) {
                continue;
            }
            if (!$isAdmin && $this->isExcludeField($table, $field) && !$this->canUserReadField($table, $field, $resolvedUser)) {
                continue;
            }
            $filtered[$field] = $value;
        }

        return $filtered;
    }

    /**
     * Sanitize `rawRecord` entries on a list of enriched records (including
     * nested translation slots) before the records are passed to pagination,
     * PSR-14 view-variable listeners, or Fluid templates.
     *
     * @param array<int, array<string, mixed>> $records
     * @return array<int, array<string, mixed>>
     */
    public function sanitizeRecordsForView(
        string $table,
        array $records,
        ?BackendUserAuthentication $backendUser = null,
    ): array {
        foreach ($records as $recordIndex => $record) {
            if (is_array($record['rawRecord'] ?? null)) {
                $record['rawRecord'] = $this->filterRawRecordForView(
                    $table,
                    ArrayUtility::stringKeyArray($record['rawRecord']),
                    $backendUser,
                );
            }
            if (is_array($record['translations'] ?? null)) {
                foreach ($record['translations'] as $slotIndex => $slot) {
                    if (is_array($slot) && is_array($slot['rawRecord'] ?? null)) {
                        $slot['rawRecord'] = $this->filterRawRecordForView(
                            $table,
                            ArrayUtility::stringKeyArray($slot['rawRecord']),
                            $backendUser,
                        );
                        $record['translations'][$slotIndex] = $slot;
                    }
                }
            }
            $records[$recordIndex] = $record;
        }

        return $records;
    }

    private function getBackendUser(): ?BackendUserAuthentication
    {
        $user = $GLOBALS['BE_USER'] ?? null;

        return $user instanceof BackendUserAuthentication ? $user : null;
    }
}
