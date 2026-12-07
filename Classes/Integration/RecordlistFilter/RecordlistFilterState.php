<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Integration\RecordlistFilter;

use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\SingletonInterface;

/**
 * Adapter around georgringer/recordlist-filter's user-settings storage format
 * (`$BE_USER->uc['recordlist_filter'][<table>]`).
 *
 * Keeps all knowledge of the third-party storage layout in one class.
 */
final readonly class RecordlistFilterState implements SingletonInterface
{
    private const string USER_CONFIG_KEY = 'recordlist_filter';

    public function hasSavedFilter(string $table, ?BackendUserAuthentication $backendUser = null): bool
    {
        if ($table === '') {
            return false;
        }

        return $this->hasNonEmptyRules($this->getStoredFilters($backendUser)[$table] ?? null);
    }

    public function hasSavedOverviewFilter(string $table, ?BackendUserAuthentication $backendUser = null): bool
    {
        if ($table === '') {
            return false;
        }

        return $this->isOverviewGroup($this->getStoredFilters($backendUser)[$table] ?? null);
    }

    /**
     * Tables that currently have a saved rule set with the overview flag set.
     *
     * @return list<string>
     */
    public function getTablesWithSavedOverviewFilters(?BackendUserAuthentication $backendUser = null): array
    {
        $tables = [];
        foreach ($this->getStoredFilters($backendUser) as $table => $group) {
            if ($table !== '' && $this->isOverviewGroup($group)) {
                $tables[] = $table;
            }
        }

        return $tables;
    }

    /**
     * Whether a saved rule set is in effect for the current list request:
     * single-table mode checks that table; all-tables mode checks any table
     * with the overview flag.
     */
    public function hasEffectiveSavedFilterForRequest(string $selectedTable, ?BackendUserAuthentication $backendUser = null): bool
    {
        if ($selectedTable !== '') {
            return $this->hasSavedFilter($selectedTable, $backendUser);
        }

        return $this->getTablesWithSavedOverviewFilters($backendUser) !== [];
    }

    /**
     * @return array<string, mixed>
     */
    private function getStoredFilters(?BackendUserAuthentication $backendUser): array
    {
        $user = $backendUser ?? $this->getBackendUser();
        if (!$user instanceof BackendUserAuthentication) {
            return [];
        }

        $stored = $user->uc[self::USER_CONFIG_KEY] ?? null;
        if (!is_array($stored)) {
            return [];
        }

        $normalized = [];
        foreach ($stored as $table => $group) {
            if (is_string($table)) {
                $normalized[$table] = $group;
            }
        }

        return $normalized;
    }

    private function hasNonEmptyRules(mixed $group): bool
    {
        return is_array($group)
            && is_array($group['rules'] ?? null)
            && $group['rules'] !== [];
    }

    private function isOverviewGroup(mixed $group): bool
    {
        if (!$this->hasNonEmptyRules($group) || !is_array($group)) {
            return false;
        }

        $overview = $group['overview'] ?? false;
        if (is_bool($overview)) {
            return $overview;
        }
        if (is_int($overview)) {
            return $overview !== 0;
        }

        return is_string($overview) && $overview !== '' && $overview !== '0';
    }

    private function getBackendUser(): ?BackendUserAuthentication
    {
        $user = $GLOBALS['BE_USER'] ?? null;

        return $user instanceof BackendUserAuthentication ? $user : null;
    }
}
