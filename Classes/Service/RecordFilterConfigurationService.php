<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Service;

use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\BigIntType;
use Doctrine\DBAL\Types\DateImmutableType;
use Doctrine\DBAL\Types\DateTimeImmutableType;
use Doctrine\DBAL\Types\DateTimeType;
use Doctrine\DBAL\Types\DateTimeTzImmutableType;
use Doctrine\DBAL\Types\DateTimeTzType;
use Doctrine\DBAL\Types\DateType;
use Doctrine\DBAL\Types\IntegerType;
use Doctrine\DBAL\Types\SmallIntType;
use Doctrine\DBAL\Types\Type;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\Database\Query\Restriction\WorkspaceRestriction;
use TYPO3\CMS\Core\DataHandling\TableColumnType;
use TYPO3\CMS\Core\Localization\LanguageService;
use TYPO3\CMS\Core\Schema\TcaSchemaFactory;
use TYPO3\CMS\Core\SingletonInterface;
use TYPO3\CMS\Core\Type\Bitmask\Permission;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use Webconsulting\RecordsListTypes\Utility\ArrayUtility;
use Webconsulting\RecordsListTypes\Utility\WorkspaceOverlaySqlUtility;

/**
 * Resolves configurable record filters from Page TSconfig, TCA and database schema.
 */
final class RecordFilterConfigurationService implements SingletonInterface
{
    private const string LABEL_DOMAIN = 'records_list_types.messages';

    /**
     * Per-request cache keyed by the current PSR-7 request object so repeated
     * lookups within one request reuse resolved filters, warnings, category
     * options and database column metadata without leaking across requests.
     *
     * @var \WeakMap<ServerRequestInterface, array<string, mixed>>
     */
    private readonly \WeakMap $requestCache;

    public function __construct(
        private readonly TcaSchemaFactory $tcaSchemaFactory,
        private readonly ConnectionPool $connectionPool,
        private readonly TcaTableConfigurationService $tcaConfigurationService,
        private readonly Context $context,
        private readonly RecordFilterProviderResolver $providerResolver,
    ) {
        $this->requestCache = new \WeakMap();
    }

    public function isEnabled(int $pageId): bool
    {
        return $this->providerResolver->isNativeActive($pageId);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getFiltersForTable(string $table, int $pageId): array
    {
        return $this->resolveTableConfiguration($table, $pageId)['filters'];
    }

    /**
     * @return list<string>
     */
    public function getWarningsForTable(string $table, int $pageId): array
    {
        return $this->resolveTableConfiguration($table, $pageId)['warnings'];
    }

    /**
     * @return array<string, mixed>
     */
    public function getTca(string $table): array
    {
        $allTca = is_array($GLOBALS['TCA'] ?? null) ? $GLOBALS['TCA'] : [];
        $tca = $allTca[$table] ?? [];
        return is_array($tca) ? ArrayUtility::stringKeyArray($tca) : [];
    }

    /**
     * @return list<string>
     */
    public function resolveFields(string $table, string $fields): array
    {
        $result = [];
        foreach (GeneralUtility::trimExplode(',', $fields, true) as $field) {
            $resolved = $this->resolveFieldAlias($table, $field);
            if ($resolved !== '' && $this->fieldExists($table, $resolved) && $this->canUserReadField($table, $resolved)) {
                $result[] = $resolved;
            }
        }

        return array_values(array_unique($result));
    }

    public function fieldExists(string $table, string $field): bool
    {
        if (!$this->isKnownTcaOrSystemField($table, $field)) {
            return false;
        }

        return $this->hasDatabaseColumn($table, $field);
    }

    public function hasDatabaseColumn(string $table, string $field): bool
    {
        return isset($this->getDatabaseColumns($table)[strtolower($field)]);
    }

    public function getColumnType(string $table, string $field): ?Type
    {
        return $this->getDatabaseColumns($table)[strtolower($field)] ?? null;
    }

    public function getColumnParameterType(string $table, string $field): ParameterType
    {
        $type = $this->getColumnType($table, $field);
        if ($type instanceof IntegerType || $type instanceof SmallIntType || $type instanceof BigIntType) {
            return ParameterType::INTEGER;
        }

        return ParameterType::STRING;
    }

    /**
     * @return 'date'|'datetime'|'timestamp'
     */
    public function getDateColumnKind(string $table, string $field): string
    {
        $fieldConfig = $this->getFieldConfig($table, $field);
        $config = is_array($fieldConfig['config'] ?? null) ? $fieldConfig['config'] : [];
        $dbType = is_string($config['dbType'] ?? null) ? strtolower($config['dbType']) : '';
        if ($dbType === 'date') {
            return 'date';
        }
        if ($dbType === 'datetime') {
            return 'datetime';
        }

        $type = $this->getColumnType($table, $field);
        if ($type instanceof DateType || $type instanceof DateImmutableType) {
            return 'date';
        }
        if ($type instanceof DateTimeType
            || $type instanceof DateTimeImmutableType
            || $type instanceof DateTimeTzType
            || $type instanceof DateTimeTzImmutableType
        ) {
            return 'datetime';
        }

        return 'timestamp';
    }

    public function canUserReadField(string $table, string $field): bool
    {
        $backendUser = $this->getBackendUser();
        if (!$backendUser instanceof BackendUserAuthentication || $backendUser->isAdmin()) {
            return true;
        }
        if (!$backendUser->check('tables_select', $table)) {
            return false;
        }

        if ($this->isExcludeField($table, $field)) {
            return $backendUser->check('non_exclude_fields', $table . ':' . $field);
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function getFieldConfig(string $table, string $field): array
    {
        $tca = $this->getTca($table);
        $columns = is_array($tca['columns'] ?? null) ? $tca['columns'] : [];
        $column = $columns[$field] ?? [];
        return is_array($column) ? ArrayUtility::stringKeyArray($column) : [];
    }

    public function getFieldLabel(string $table, string $field): string
    {
        $tca = $this->tcaConfigurationService->getTcaForTable($table);

        return $this->tcaConfigurationService->getFieldLabel($field, $tca['columns'], $tca['ctrl']);
    }

    /**
     * @return array<int, array{value: string, label: string, primaryLabel: string, translationLabel: string, fullLabel: string}>
     */
    public function getCategoryOptions(): array
    {
        if (!$this->tcaSchemaFactory->has('sys_category')) {
            return [];
        }

        $cacheKey = 'categories:' . $this->getCurrentWorkspaceId() . ':' . $this->getUserCacheKey();
        $cached = $this->getFromRequestCache($cacheKey);
        if (is_array($cached)) {
            /** @var array<int, array{value: string, label: string, primaryLabel: string, translationLabel: string, fullLabel: string}> $cached */
            return $cached;
        }

        $options = $this->loadCategoryOptions();
        $this->storeInRequestCache($cacheKey, $options);

        return $options;
    }

    /**
     * @return array{filters: array<int, array<string, mixed>>, warnings: list<string>}
     */
    private function resolveTableConfiguration(string $table, int $pageId): array
    {
        $cacheKey = 'table:' . $this->getCurrentWorkspaceId() . ':' . $this->getUserCacheKey() . ':' . $pageId . ':' . $table;
        $cached = $this->getFromRequestCache($cacheKey);
        if (is_array($cached) && isset($cached['filters'], $cached['warnings']) && is_array($cached['filters']) && is_array($cached['warnings'])) {
            /** @var array{filters: array<int, array<string, mixed>>, warnings: list<string>} $cached */
            return $cached;
        }

        $resolved = $this->buildTableConfiguration($table, $pageId);
        $this->storeInRequestCache($cacheKey, $resolved);

        return $resolved;
    }

    /**
     * @return array{filters: array<int, array<string, mixed>>, warnings: list<string>}
     */
    private function buildTableConfiguration(string $table, int $pageId): array
    {
        if (!$this->isEnabled($pageId) || !$this->tcaSchemaFactory->has($table)) {
            return ['filters' => [], 'warnings' => []];
        }

        $backendUser = $this->getBackendUser();
        if ($backendUser instanceof BackendUserAuthentication && !$backendUser->isAdmin() && !$backendUser->check('tables_select', $table)) {
            return ['filters' => [], 'warnings' => []];
        }

        $config = $this->getFilterTsConfig($pageId);
        $tableConfig = $this->getTableConfig($config, $table);
        if ($tableConfig !== [] && !$this->parseBoolean($tableConfig['enabled'] ?? '1')) {
            return ['filters' => [], 'warnings' => []];
        }

        $filterIds = $this->resolveFilterIds($config, $tableConfig);
        $filters = [];
        $warnings = [];
        foreach ($filterIds as $filterId) {
            $filter = $this->buildFilter($table, $filterId, $config, $tableConfig, $warnings);
            if ($filter !== null) {
                $filters[] = $filter;
            }
        }

        return [
            'filters' => $filters,
            'warnings' => $warnings,
        ];
    }

    /**
     * @return array<int, array{value: string, label: string, primaryLabel: string, translationLabel: string, fullLabel: string}>
     */
    private function loadCategoryOptions(): array
    {
        $workspaceId = $this->getCurrentWorkspaceId();
        $schema = $this->tcaSchemaFactory->get('sys_category');
        $isWorkspaceAware = $schema->isWorkspaceAware();

        $queryBuilder = $this->connectionPool->getQueryBuilderForTable('sys_category');
        $queryBuilder->getRestrictions()
            ->removeAll()
            ->add(GeneralUtility::makeInstance(DeletedRestriction::class));

        if (WorkspaceOverlaySqlUtility::isWorkspaceOverlayActive($schema, $workspaceId)) {
            $queryBuilder->andWhere(
                WorkspaceOverlaySqlUtility::buildShownRecordsCondition($queryBuilder, 'sys_category', $schema, $workspaceId),
            );
        } else {
            $queryBuilder->getRestrictions()->add(GeneralUtility::makeInstance(WorkspaceRestriction::class, 0));
        }

        $backendUser = $this->getBackendUser();
        if ($backendUser instanceof BackendUserAuthentication && !$backendUser->isAdmin()) {
            $permsClause = $backendUser->getPagePermsClause(Permission::PAGE_SHOW);
            $pagesSubQuery = $this->connectionPool->getQueryBuilderForTable('pages');
            $pagesSubQuery->getRestrictions()
                ->removeAll()
                ->add(GeneralUtility::makeInstance(DeletedRestriction::class))
                ->add(GeneralUtility::makeInstance(WorkspaceRestriction::class, $workspaceId));
            $pagesSubQuery
                ->select('pages.uid')
                ->from('pages')
                ->where($permsClause);
            $queryBuilder->andWhere(
                $queryBuilder->expr()->or(
                    $queryBuilder->expr()->eq('sys_category.pid', 0),
                    $queryBuilder->expr()->in('sys_category.pid', $pagesSubQuery->getSQL()),
                ),
            );
        }

        $selectColumns = ['uid', 'pid', 'title', 'parent', 'sys_language_uid', 'l10n_parent'];
        if ($isWorkspaceAware) {
            $selectColumns[] = 't3ver_oid';
        }

        $rows = $queryBuilder
            ->select(...$selectColumns)
            ->from('sys_category')
            ->orderBy('l10n_parent')
            ->addOrderBy('sys_language_uid')
            ->addOrderBy('title')
            ->executeQuery()
            ->fetchAllAssociative();

        $defaultLanguageCategories = [];
        $translationsByParent = [];
        foreach ($rows as $row) {
            $uidRaw = $row['uid'] ?? null;
            $title = $row['title'] ?? '';
            if (!is_numeric($uidRaw)) {
                continue;
            }
            $uid = (int)$uidRaw;
            $t3verOid = $isWorkspaceAware && is_numeric($row['t3ver_oid'] ?? null) ? (int)$row['t3ver_oid'] : 0;
            $effectiveUid = $t3verOid > 0 ? $t3verOid : $uid;
            $languageUid = is_numeric($row['sys_language_uid'] ?? null) ? (int)$row['sys_language_uid'] : 0;
            $parentUid = is_numeric($row['l10n_parent'] ?? null) ? (int)$row['l10n_parent'] : 0;
            $treeParentUid = is_numeric($row['parent'] ?? null) ? (int)$row['parent'] : 0;
            $label = is_scalar($title) && trim((string)$title) !== '' ? trim((string)$title) : (string)$effectiveUid;

            if ($languageUid > 0 && $parentUid > 0) {
                $translationsByParent[$parentUid][] = [
                    'uid' => $effectiveUid,
                    'label' => $label,
                    'languageUid' => $languageUid,
                ];
                continue;
            }

            $defaultLanguageCategories[$effectiveUid] = [
                'uid' => $effectiveUid,
                'parent' => $treeParentUid,
                'label' => $label,
            ];
        }

        if ($backendUser instanceof BackendUserAuthentication && !$backendUser->isAdmin()) {
            $defaultLanguageCategories = $this->filterByCategoryMounts($defaultLanguageCategories, $backendUser);
        }

        uasort($defaultLanguageCategories, static fn(array $a, array $b): int => strcasecmp($a['label'], $b['label']));

        $options = [];
        foreach ($defaultLanguageCategories as $category) {
            $uid = $category['uid'];
            $translations = $translationsByParent[$uid] ?? [];
            usort($translations, static function (array $a, array $b): int {
                $languageComparison = $a['languageUid'] <=> $b['languageUid'];
                return $languageComparison !== 0 ? $languageComparison : strcasecmp($a['label'], $b['label']);
            });

            $translationLabels = array_map(static fn(array $translation): string => $translation['label'], $translations);
            $relatedUids = array_values(array_unique(array_merge(
                [$uid],
                array_map(static fn(array $translation): int => $translation['uid'], $translations),
            )));
            $translationLabel = implode(', ', $translationLabels);
            $primaryLabel = $category['label'];
            $options[] = [
                'value' => implode(',', $relatedUids),
                'label' => $translationLabel !== '' ? $primaryLabel . ' (' . $translationLabel . ')' : $primaryLabel,
                'primaryLabel' => $primaryLabel,
                'translationLabel' => $translationLabel,
                'fullLabel' => $translationLabel !== '' ? $primaryLabel . ' (' . $translationLabel . ')' : $primaryLabel,
            ];
        }

        return $options;
    }

    /**
     * @param array<int, array{uid: int, parent: int, label: string}> $categories
     * @return array<int, array{uid: int, parent: int, label: string}>
     */
    private function filterByCategoryMounts(array $categories, BackendUserAuthentication $backendUser): array
    {
        $mountPoints = array_values(array_filter(
            array_map(static fn(mixed $id): int => is_numeric($id) ? (int)$id : 0, $backendUser->getCategoryMountPoints()),
            static fn(int $id): bool => $id > 0,
        ));
        if ($mountPoints === []) {
            return $categories;
        }

        $childrenByParent = [];
        foreach ($categories as $uid => $category) {
            $childrenByParent[$category['parent']][] = $uid;
        }

        $allowed = [];
        $queue = $mountPoints;
        while ($queue !== []) {
            $current = array_shift($queue);
            if (isset($allowed[$current])) {
                continue;
            }
            $allowed[$current] = true;
            foreach ($childrenByParent[$current] ?? [] as $childUid) {
                if (!isset($allowed[$childUid])) {
                    $queue[] = $childUid;
                }
            }
        }

        return array_intersect_key($categories, $allowed);
    }

    /**
     * @return array<string, Type> Lowercased column name => DBAL Type
     */
    private function getDatabaseColumns(string $table): array
    {
        $cacheKey = 'dbColumns:' . $table;
        $cached = $this->getFromRequestCache($cacheKey);
        if (is_array($cached)) {
            /** @var array<string, Type> $cached */
            return $cached;
        }

        $columns = [];
        if ($table !== '') {
            try {
                $schemaManager = $this->connectionPool->getConnectionForTable($table)->createSchemaManager();
                foreach ($schemaManager->introspectTableColumnsByUnquotedName($table) as $column) {
                    $name = strtolower($column->getObjectName()->getIdentifier()->getValue());
                    $columns[$name] = $column->getType();
                }
            } catch (\Throwable) {
                $columns = [];
            }
        }

        $this->storeInRequestCache($cacheKey, $columns);

        return $columns;
    }

    private function isKnownTcaOrSystemField(string $table, string $field): bool
    {
        if (in_array($field, ['uid', 'pid'], true)) {
            return true;
        }
        if ($this->schemaFieldExists($table, $field)) {
            return true;
        }
        $tca = $this->getTca($table);
        $columns = is_array($tca['columns'] ?? null) ? $tca['columns'] : [];
        if (isset($columns[$field])) {
            return true;
        }
        $ctrl = is_array($tca['ctrl'] ?? null) ? $tca['ctrl'] : [];
        $enableColumns = is_array($ctrl['enablecolumns'] ?? null) ? $ctrl['enablecolumns'] : [];

        return in_array($field, array_filter([
            $ctrl['label'] ?? null,
            $ctrl['crdate'] ?? null,
            $ctrl['tstamp'] ?? null,
            $ctrl['sortby'] ?? null,
            $enableColumns['disabled'] ?? null,
        ], is_string(...)), true);
    }

    private function isExcludeField(string $table, string $field): bool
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

        $column = $this->getFieldConfig($table, $field);

        return (bool)($column['exclude'] ?? false);
    }

    /**
     * @return array<string, mixed>
     */
    private function getFilterTsConfig(int $pageId): array
    {
        return ArrayUtility::arrayPath(
            BackendUtility::getPagesTSconfig($pageId),
            ['mod.', 'web_list.', 'filters.'],
        );
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    private function getTableConfig(array $config, string $table): array
    {
        $tables = is_array($config['table.'] ?? null) ? $config['table.'] : [];
        $tableConfig = $tables[$table . '.'] ?? [];
        return is_array($tableConfig) ? ArrayUtility::stringKeyArray($tableConfig) : [];
    }

    /**
     * @param array<string, mixed> $globalConfig
     * @param array<string, mixed> $tableConfig
     * @return list<string>
     */
    private function resolveFilterIds(array $globalConfig, array $tableConfig): array
    {
        $configured = $tableConfig['fields'] ?? $globalConfig['fields'] ?? null;
        if (is_scalar($configured)) {
            $fields = GeneralUtility::trimExplode(',', (string)$configured, true);
            if (in_array('none', $fields, true)) {
                return [];
            }
            if ($fields !== []) {
                return $fields;
            }
        }

        $defaults = $tableConfig['autoDefaults'] ?? $globalConfig['autoDefaults'] ?? 'title';
        return is_scalar($defaults) ? GeneralUtility::trimExplode(',', (string)$defaults, true) : ['title'];
    }

    /**
     * @param array<string, mixed> $globalConfig
     * @param array<string, mixed> $tableConfig
     * @param list<string> $warnings
     * @return array<string, mixed>|null
     */
    private function buildFilter(
        string $table,
        string $filterId,
        array $globalConfig,
        array $tableConfig,
        array &$warnings,
    ): ?array {
        if (in_array($filterId, ['llm', 'ai'], true)) {
            return null;
        }

        $filterConfig = $this->getFilterConfig($filterId, $globalConfig, $tableConfig);
        if (!$this->parseBoolean($filterConfig['enabled'] ?? '1')) {
            return null;
        }

        $type = is_string($filterConfig['type'] ?? null) ? $filterConfig['type'] : $this->defaultTypeForId($filterId);
        return match ($type) {
            'text', 'search' => $this->buildTextFilter($table, $filterId, $filterConfig, $warnings),
            'boolean' => $this->buildBooleanFilter($table, $filterId, $filterConfig, $warnings),
            'dateRange', 'date-range' => $this->buildDateRangeFilter($table, $filterId, $filterConfig, $warnings),
            'select' => $this->buildSelectFilter($table, $filterId, $filterConfig, $warnings),
            'category', 'categories' => $this->buildCategoryFilter($table, $filterId, $filterConfig, $warnings),
            default => $this->recordUnknownTypeWarning($filterId, $type, $warnings),
        };
    }

    /**
     * @param list<string> $warnings
     */
    private function recordUnknownTypeWarning(string $filterId, string $type, array &$warnings): null
    {
        $warnings[] = $this->translateWithArguments(
            'filter.warning.unknownType',
            ['filter' => $filterId, 'type' => $type],
            sprintf('Filter “%s” was skipped because type “%s” is not supported.', $filterId, $type),
        );

        return null;
    }

    /**
     * @param array<string, mixed> $globalConfig
     * @param array<string, mixed> $tableConfig
     * @return array<string, mixed>
     */
    private function getFilterConfig(string $filterId, array $globalConfig, array $tableConfig): array
    {
        $globalPreset = [];
        $presets = is_array($globalConfig['presets.'] ?? null) ? $globalConfig['presets.'] : [];
        if (is_array($presets[$filterId . '.'] ?? null)) {
            $globalPreset = ArrayUtility::stringKeyArray($presets[$filterId . '.']);
        }
        $localRaw = $tableConfig[$filterId . '.'] ?? [];
        $local = is_array($localRaw) ? ArrayUtility::stringKeyArray($localRaw) : [];
        return ArrayUtility::stringKeyArray(array_replace_recursive($globalPreset, $local));
    }

    /**
     * @param array<string, mixed> $filterConfig
     * @param list<string> $warnings
     * @return array<string, mixed>|null
     */
    private function buildTextFilter(string $table, string $filterId, array $filterConfig, array &$warnings): ?array
    {
        $fieldsRaw = is_scalar($filterConfig['fields'] ?? null) ? (string)$filterConfig['fields'] : '';
        $fieldRaw = is_scalar($filterConfig['field'] ?? null) ? (string)$filterConfig['field'] : '';
        $rawList = $fieldsRaw !== '' ? $fieldsRaw : ($fieldRaw !== '' ? $fieldRaw : 'label');

        $readableFields = [];
        $missingColumnFields = [];
        $droppedByPermission = false;
        foreach (GeneralUtility::trimExplode(',', $rawList, true) as $rawField) {
            $resolved = $this->resolveFieldAlias($table, $rawField);
            if ($resolved === '') {
                continue;
            }
            if (!$this->fieldExists($table, $resolved)) {
                $missingColumnFields[] = $resolved;
                continue;
            }
            if (!$this->canUserReadField($table, $resolved)) {
                $droppedByPermission = true;
                continue;
            }
            $readableFields[] = $resolved;
        }

        $readableFields = array_values(array_unique($readableFields));
        if ($readableFields === []) {
            if (!$droppedByPermission && $missingColumnFields !== []) {
                $warnings[] = $this->translateWithArguments(
                    'filter.warning.noDatabaseColumn',
                    ['filter' => $filterId, 'field' => implode(', ', array_values(array_unique($missingColumnFields)))],
                    sprintf('Filter “%s” was skipped because field “%s” has no database column.', $filterId, implode(', ', array_values(array_unique($missingColumnFields)))),
                );
            }
            return null;
        }

        return [
            'id' => $filterId,
            'type' => 'text',
            'label' => $this->resolveFilterLabel($filterConfig, $this->getFieldLabel($table, $readableFields[0])),
            'fields' => $readableFields,
            'placeholder' => is_string($filterConfig['placeholder'] ?? null) ? $filterConfig['placeholder'] : '',
        ];
    }

    /**
     * @param array<string, mixed> $filterConfig
     * @param list<string> $warnings
     * @return array<string, mixed>|null
     */
    private function buildBooleanFilter(string $table, string $filterId, array $filterConfig, array &$warnings): ?array
    {
        $field = $this->resolveValidatedSingleField($table, $filterId, $filterConfig, $filterId === 'hidden' ? 'hidden' : '', $warnings);
        if ($field === '') {
            return null;
        }

        return [
            'id' => $filterId,
            'type' => 'boolean',
            'label' => $this->resolveFilterLabel($filterConfig, $this->getFieldLabel($table, $field)),
            'field' => $field,
            'options' => [
                ['value' => '', 'label' => $this->resolveOptionLabel($filterConfig, 'anyLabel', $this->translate('filter.option.any', 'Any'))],
                ['value' => '0', 'label' => $this->resolveOptionLabel($filterConfig, 'falseLabel', $this->translate('state.visible', 'Visible'))],
                ['value' => '1', 'label' => $this->resolveOptionLabel($filterConfig, 'trueLabel', $this->translate('state.hidden', 'Hidden'))],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $filterConfig
     * @param list<string> $warnings
     * @return array<string, mixed>|null
     */
    private function buildDateRangeFilter(string $table, string $filterId, array $filterConfig, array &$warnings): ?array
    {
        $field = $this->resolveValidatedSingleField($table, $filterId, $filterConfig, 'date', $warnings);
        if ($field === '') {
            return null;
        }

        return [
            'id' => $filterId,
            'type' => 'dateRange',
            'label' => $this->resolveFilterLabel($filterConfig, $this->getFieldLabel($table, $field)),
            'field' => $field,
        ];
    }

    /**
     * @param array<string, mixed> $filterConfig
     * @param list<string> $warnings
     * @return array<string, mixed>|null
     */
    private function buildSelectFilter(string $table, string $filterId, array $filterConfig, array &$warnings): ?array
    {
        $field = $this->resolveValidatedSingleField($table, $filterId, $filterConfig, '', $warnings);
        if ($field === '') {
            return null;
        }
        $options = $this->getSelectOptions($table, $field);
        if ($options === []) {
            $warnings[] = $this->translateWithArguments(
                'filter.warning.noStaticOptions',
                ['filter' => $filterId, 'field' => $field],
                sprintf('Filter “%s” was skipped because field “%s” defines no static options.', $filterId, $field),
            );
            return null;
        }

        array_unshift($options, ['value' => '', 'label' => $this->translate('filter.option.any', 'Any')]);
        return [
            'id' => $filterId,
            'type' => 'select',
            'label' => $this->resolveFilterLabel($filterConfig, $this->getFieldLabel($table, $field)),
            'field' => $field,
            'options' => $options,
        ];
    }

    /**
     * @param array<string, mixed> $filterConfig
     * @param list<string> $warnings
     * @return array<string, mixed>|null
     */
    private function buildCategoryFilter(string $table, string $filterId, array $filterConfig, array &$warnings): ?array
    {
        $field = $this->resolveValidatedSingleField($table, $filterId, $filterConfig, 'category', $warnings);
        if ($field === '') {
            return null;
        }
        $options = $this->getCategoryOptions();
        if ($options === []) {
            return null;
        }

        $anyLabel = $this->translate('filter.option.any', 'Any');
        array_unshift($options, [
            'value' => '',
            'label' => $anyLabel,
            'primaryLabel' => $anyLabel,
            'translationLabel' => '',
            'fullLabel' => $anyLabel,
        ]);
        return [
            'id' => $filterId,
            'type' => 'category',
            'label' => $this->resolveFilterLabel($filterConfig, $this->getFieldLabel($table, $field)),
            'field' => $field,
            'options' => $options,
        ];
    }

    /**
     * Resolves a single-field filter column, checks database existence and user
     * read permission, and records a configuration warning only when an explicit
     * field lacks a database column (never when hidden by permissions or when a
     * built-in alias does not apply to the table).
     *
     * @param array<string, mixed> $filterConfig
     * @param list<string> $warnings
     */
    private function resolveValidatedSingleField(
        string $table,
        string $filterId,
        array $filterConfig,
        string $fallbackAlias,
        array &$warnings,
    ): string {
        $fieldRaw = is_scalar($filterConfig['field'] ?? null) ? trim((string)$filterConfig['field']) : '';
        $field = $fieldRaw !== '' ? $this->resolveFieldAlias($table, $fieldRaw) : $this->resolveFieldAlias($table, $fallbackAlias);
        if ($field === '') {
            return '';
        }
        if (!$this->fieldExists($table, $field)) {
            $warnings[] = $this->translateWithArguments(
                'filter.warning.noDatabaseColumn',
                ['filter' => $filterId, 'field' => $field],
                sprintf('Filter “%s” was skipped because field “%s” has no database column.', $filterId, $field),
            );
            return '';
        }
        if (!$this->canUserReadField($table, $field)) {
            return '';
        }

        return $field;
    }

    private function resolveFieldAlias(string $table, string $field): string
    {
        $field = trim($field);
        if ($field === '') {
            return '';
        }
        $tca = $this->getTca($table);
        $ctrl = is_array($tca['ctrl'] ?? null) ? $tca['ctrl'] : [];
        $columns = is_array($tca['columns'] ?? null) ? $tca['columns'] : [];

        if (in_array($field, ['label', 'title'], true)) {
            $label = $ctrl['label'] ?? '';
            return is_string($label) && $label !== '' ? $label : 'uid';
        }
        if ($field === 'hidden') {
            $enableColumns = is_array($ctrl['enablecolumns'] ?? null) ? $ctrl['enablecolumns'] : [];
            $disabled = $enableColumns['disabled'] ?? '';
            return is_string($disabled) ? $disabled : '';
        }
        if (in_array($field, ['date', 'datetime'], true)) {
            foreach (['datetime', 'date', 'starttime'] as $candidate) {
                if (isset($columns[$candidate])) {
                    return $candidate;
                }
            }
            $crdate = $ctrl['crdate'] ?? '';
            return is_string($crdate) ? $crdate : '';
        }
        if (in_array($field, ['category', 'categories'], true)) {
            return $this->resolveCategoryField($table);
        }
        if ($field === 'teaser') {
            foreach (['teaser', 'abstract', 'description', 'bodytext', 'short'] as $candidate) {
                if (isset($columns[$candidate])) {
                    return $candidate;
                }
            }
            return '';
        }

        return $field;
    }

    private function defaultTypeForId(string $filterId): string
    {
        return match ($filterId) {
            'hidden' => 'boolean',
            'date', 'datetime', 'dateRange', 'timeRange' => 'dateRange',
            'category', 'categories' => 'category',
            default => 'text',
        };
    }

    private function parseBoolean(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value)) {
            return $value !== 0;
        }
        if (!is_scalar($value)) {
            return false;
        }
        return !in_array(strtolower((string)$value), ['0', 'false', 'no', 'off', ''], true);
    }

    /**
     * @param array<string, mixed> $filterConfig
     */
    private function resolveFilterLabel(array $filterConfig, string $fallback): string
    {
        $label = is_string($filterConfig['label'] ?? null) ? $filterConfig['label'] : '';
        return $label !== '' ? $this->translateLabel($label, $fallback) : $fallback;
    }

    /**
     * @param array<string, mixed> $filterConfig
     */
    private function resolveOptionLabel(array $filterConfig, string $key, string $fallback): string
    {
        $label = is_string($filterConfig[$key] ?? null) ? $filterConfig[$key] : '';
        return $label !== '' ? $this->translateLabel($label, $fallback) : $fallback;
    }

    private function translateLabel(string $label, string $fallback): string
    {
        return $this->tcaConfigurationService->translateTcaLabel($label, $fallback);
    }

    private function translate(string $key, string $fallback): string
    {
        $translated = $this->getLanguageService()?->sL(self::LABEL_DOMAIN . ':' . $key) ?? '';
        return $translated !== '' ? $translated : $fallback;
    }

    /**
     * @param array<string, string|int> $arguments
     */
    private function translateWithArguments(string $key, array $arguments, string $fallback): string
    {
        $translated = $this->getLanguageService()?->translate($key, self::LABEL_DOMAIN, $arguments);
        if (is_string($translated) && $translated !== '') {
            return $translated;
        }
        if ($translated instanceof \Stringable && (string)$translated !== '') {
            return (string)$translated;
        }

        return $fallback;
    }

    private function getLanguageService(): ?LanguageService
    {
        $lang = $GLOBALS['LANG'] ?? null;
        return $lang instanceof LanguageService ? $lang : null;
    }

    private function getBackendUser(): ?BackendUserAuthentication
    {
        $user = $GLOBALS['BE_USER'] ?? null;
        return $user instanceof BackendUserAuthentication ? $user : null;
    }

    private function getCurrentWorkspaceId(): int
    {
        $workspaceId = $this->context->getPropertyFromAspect('workspace', 'id', 0);
        return is_numeric($workspaceId) ? max(0, (int)$workspaceId) : 0;
    }

    private function getUserCacheKey(): string
    {
        $backendUser = $this->getBackendUser();
        if (!$backendUser instanceof BackendUserAuthentication) {
            return 'anon';
        }
        $userId = is_numeric($backendUser->user['uid'] ?? null) ? (int)$backendUser->user['uid'] : 0;
        if ($backendUser->isAdmin()) {
            return 'admin:' . $userId;
        }
        $nonExclude = is_string($backendUser->groupData['non_exclude_fields'] ?? null) ? $backendUser->groupData['non_exclude_fields'] : '';
        $tablesSelect = is_string($backendUser->groupData['tables_select'] ?? null) ? $backendUser->groupData['tables_select'] : '';
        $mounts = implode(',', array_map(static fn(mixed $v): string => is_scalar($v) ? (string)$v : '', $backendUser->getCategoryMountPoints()));

        return 'user:' . $userId . ':' . md5($tablesSelect . '|' . $nonExclude . '|' . $mounts);
    }

    private function getCurrentRequest(): ?ServerRequestInterface
    {
        $request = $GLOBALS['TYPO3_REQUEST'] ?? null;
        return $request instanceof ServerRequestInterface ? $request : null;
    }

    private function getFromRequestCache(string $key): mixed
    {
        $request = $this->getCurrentRequest();
        if (!$request instanceof ServerRequestInterface || !isset($this->requestCache[$request])) {
            return null;
        }

        return $this->requestCache[$request][$key] ?? null;
    }

    private function storeInRequestCache(string $key, mixed $value): void
    {
        $request = $this->getCurrentRequest();
        if (!$request instanceof ServerRequestInterface) {
            return;
        }

        $entries = $this->requestCache[$request] ?? [];
        $entries[$key] = $value;
        $this->requestCache[$request] = $entries;
    }

    private function schemaFieldExists(string $table, string $field): bool
    {
        if (!$this->tcaSchemaFactory->has($table)) {
            return false;
        }

        try {
            return $this->tcaSchemaFactory->get($table)->hasField($field);
        } catch (\Throwable) {
            return false;
        }
    }

    private function resolveCategoryField(string $table): string
    {
        $field = $this->resolveCategoryFieldFromSchema($table);
        return $field !== '' ? $field : $this->resolveCategoryFieldFromTca($table);
    }

    private function resolveCategoryFieldFromSchema(string $table): string
    {
        if (!$this->tcaSchemaFactory->has($table)) {
            return '';
        }

        try {
            $schema = $this->tcaSchemaFactory->get($table);
        } catch (\Throwable) {
            return '';
        }

        $fallbackFields = [];
        foreach ($schema->getFields() as $fieldName => $field) {
            if (!$field->isType(TableColumnType::CATEGORY)) {
                continue;
            }
            if (!$this->isManyToManyCategoryConfiguration(
                $table,
                ArrayUtility::stringValue($fieldName),
                ArrayUtility::stringKeyArray($field->getConfiguration()),
            )) {
                continue;
            }
            if ($fieldName === 'categories') {
                return 'categories';
            }
            if ($fieldName === 'category') {
                array_unshift($fallbackFields, 'category');
                continue;
            }
            $fallbackFields[] = ArrayUtility::stringValue($fieldName);
        }

        return $fallbackFields[0] ?? '';
    }

    private function resolveCategoryFieldFromTca(string $table): string
    {
        $tca = $this->getTca($table);
        $columns = is_array($tca['columns'] ?? null) ? $tca['columns'] : [];
        $fallbackFields = [];
        foreach ($columns as $fieldName => $column) {
            if (!is_array($column)) {
                continue;
            }
            $config = is_array($column['config'] ?? null) ? ArrayUtility::stringKeyArray($column['config']) : [];
            if (!$this->isManyToManyCategoryConfiguration($table, ArrayUtility::stringValue($fieldName), $config)) {
                continue;
            }
            if ($fieldName === 'categories') {
                return 'categories';
            }
            if ($fieldName === 'category') {
                array_unshift($fallbackFields, 'category');
                continue;
            }
            $fallbackFields[] = (string)$fieldName;
        }

        return $fallbackFields[0] ?? '';
    }

    /**
     * @param array<string, mixed> $config
     */
    private function isManyToManyCategoryConfiguration(string $table, string $fieldName, array $config): bool
    {
        if ($table === 'sys_category') {
            return false;
        }

        $type = is_string($config['type'] ?? null) ? $config['type'] : '';
        $foreignTable = is_string($config['foreign_table'] ?? null) ? $config['foreign_table'] : '';
        $mmTable = is_string($config['MM'] ?? null) ? $config['MM'] : '';
        $relationship = is_string($config['relationship'] ?? null) ? $config['relationship'] : '';

        if ($type === 'category') {
            return $relationship === ''
                || $relationship === 'manyToMany'
                || $mmTable === 'sys_category_record_mm';
        }

        return $foreignTable === 'sys_category'
            && $mmTable === 'sys_category_record_mm'
            && $fieldName !== '';
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    private function getSelectOptions(string $table, string $field): array
    {
        $column = $this->getFieldConfig($table, $field);
        $config = is_array($column['config'] ?? null) ? $column['config'] : [];
        $items = is_array($config['items'] ?? null) ? $config['items'] : [];
        $options = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $value = $item['value'] ?? $item[1] ?? null;
            $label = $item['label'] ?? $item[0] ?? null;
            if (!is_scalar($value) || !is_scalar($label)) {
                continue;
            }
            $options[] = [
                'value' => (string)$value,
                'label' => $this->translateLabel((string)$label, (string)$value),
            ];
        }

        return $options;
    }
}
