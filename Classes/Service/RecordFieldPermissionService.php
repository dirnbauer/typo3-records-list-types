<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Service;

use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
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

    /**
     * Strip unreadable exclude fields and password hashes from a raw database row
     * before handing it to Fluid templates.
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
            if ($this->isPasswordField($table, $field)) {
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
