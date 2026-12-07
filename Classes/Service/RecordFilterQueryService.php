<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Service;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Backend\Context\PageContext;
use TYPO3\CMS\Backend\Module\ModuleData;
use TYPO3\CMS\Backend\RecordList\DatabaseRecordList;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Expression\ExpressionBuilder;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use TYPO3\CMS\Core\Schema\TcaSchema;
use TYPO3\CMS\Core\Schema\TcaSchemaFactory;
use TYPO3\CMS\Core\SingletonInterface;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Core\Utility\MathUtility;
use Webconsulting\RecordsListTypes\Utility\WorkspaceOverlaySqlUtility;

/**
 * Applies configured record filters to TYPO3 record-list query builders using
 * a single overlay-aware and translation-aware SQL construction across LIVE,
 * workspaces, downloads and all view modes.
 */
final readonly class RecordFilterQueryService implements SingletonInterface
{
    public function __construct(
        private RecordFilterConfigurationService $configurationService,
        private RecordFilterStateService $stateService,
        private Context $context,
        private TcaSchemaFactory $tcaSchemaFactory,
        private ConnectionPool $connectionPool,
    ) {}

    /**
     * Resolves active, validated filter values for the given table and request.
     *
     * @return array<string, mixed>
     */
    public function resolveActiveFilterValues(string $table, int $pageId, ServerRequestInterface $request): array
    {
        if (!$this->configurationService->isEnabled($pageId) || !$this->tcaSchemaFactory->has($table)) {
            return [];
        }
        if ($this->stateService->getSelectedTable($request) !== $table) {
            return [];
        }

        $submittedValues = $this->stateService->getActiveValuesForTable($request, $table);
        if ($submittedValues === []) {
            return [];
        }

        $filters = $this->configurationService->getFiltersForTable($table, $pageId);
        if ($filters === []) {
            return [];
        }

        return $this->stateService->extractValidatedValues($filters, $submittedValues);
    }

    public function hasActiveConfiguredFilters(string $table, int $pageId, ServerRequestInterface $request): bool
    {
        return $this->resolveActiveFilterValues($table, $pageId, $request) !== [];
    }

    /**
     * Applies active configured filters to the query builder and returns true
     * when at least one constraint was added.
     */
    public function applyActiveFilters(
        QueryBuilder $queryBuilder,
        string $table,
        int $pageId,
        ServerRequestInterface $request,
        ?DatabaseRecordList $recordList = null,
    ): bool {
        if (!$this->tcaSchemaFactory->has($table)) {
            return false;
        }

        $activeValues = $this->resolveActiveFilterValues($table, $pageId, $request);
        if ($activeValues === []) {
            return false;
        }

        $filters = $this->configurationService->getFiltersForTable($table, $pageId);
        if ($filters === []) {
            return false;
        }

        $schema = $this->tcaSchemaFactory->get($table);
        $workspaceId = $this->getCurrentWorkspaceId();

        $conditions = [];
        foreach ($filters as $filter) {
            $id = is_string($filter['id'] ?? null) ? $filter['id'] : '';
            if ($id === '' || !array_key_exists($id, $activeValues)) {
                continue;
            }
            $condition = $this->buildFilterCondition($queryBuilder, $table, $schema, $workspaceId, $filter, $activeValues[$id]);
            if ($condition !== '') {
                $conditions[] = $condition;
            }
        }

        if ($conditions === []) {
            return false;
        }

        $combinedCondition = count($conditions) === 1
            ? $conditions[0]
            : (string)$queryBuilder->expr()->and(...$conditions);

        $overlayCondition = WorkspaceOverlaySqlUtility::wrapConditionForShownRow(
            $queryBuilder,
            $table,
            $schema,
            $workspaceId,
            $combinedCondition,
        );

        $hideTranslations = $recordList instanceof DatabaseRecordList ? $recordList->hideTranslations : '';
        if ($table !== 'pages'
            && $schema->isLanguageAware()
            && $hideTranslations !== '*'
            && !GeneralUtility::inList($hideTranslations, $table)
        ) {
            $translationLanguageIds = $this->getPositiveSelectedLanguageIds($request);
            if ($translationLanguageIds !== []) {
                $translationCondition = WorkspaceOverlaySqlUtility::buildTranslationCondition(
                    $queryBuilder,
                    $table,
                    $schema,
                    $workspaceId,
                    $translationLanguageIds,
                    $overlayCondition,
                );
                if ($translationCondition !== '') {
                    $overlayCondition = (string)$queryBuilder->expr()->or($overlayCondition, $translationCondition);
                }
            }
        }

        $queryBuilder->andWhere($overlayCondition);

        return true;
    }

    /**
     * @param array<string, mixed> $filter
     */
    private function buildFilterCondition(
        QueryBuilder $queryBuilder,
        string $table,
        TcaSchema $schema,
        int $workspaceId,
        array $filter,
        mixed $value,
    ): string {
        $type = is_string($filter['type'] ?? null) ? $filter['type'] : '';

        return match ($type) {
            'text' => $this->buildTextCondition($queryBuilder, $table, $schema, $workspaceId, $filter, $value),
            'boolean', 'select' => $this->buildExactCondition($queryBuilder, $table, $schema, $workspaceId, $filter, $value),
            'dateRange' => $this->buildDateRangeCondition($queryBuilder, $table, $filter, $value),
            'category' => $this->buildCategoryCondition($queryBuilder, $table, $filter, $value),
            default => '',
        };
    }

    /**
     * @param array<string, mixed> $filter
     */
    private function buildTextCondition(
        QueryBuilder $queryBuilder,
        string $table,
        TcaSchema $schema,
        int $workspaceId,
        array $filter,
        mixed $value,
    ): string {
        if (!is_scalar($value) || trim((string)$value) === '') {
            return '';
        }
        $fields = is_array($filter['fields'] ?? null) ? $filter['fields'] : [];
        $search = '%' . $queryBuilder->escapeLikeWildcards(trim((string)$value)) . '%';
        $searchParam = $queryBuilder->createNamedParameter($search, ParameterType::STRING);
        $escapeChar = $queryBuilder->quote('\\');

        $constraints = [];
        foreach ($fields as $field) {
            if (!is_string($field) || !$this->configurationService->fieldExists($table, $field)) {
                continue;
            }
            if ($field === 'uid' && WorkspaceOverlaySqlUtility::isWorkspaceOverlayActive($schema, $workspaceId)) {
                $textExpression = $this->castSqlExpressionToText(
                    $queryBuilder,
                    WorkspaceOverlaySqlUtility::getShownUidExpression($queryBuilder, $table, $schema, $workspaceId),
                );
            } else {
                $textExpression = $queryBuilder->castFieldToTextType($table . '.' . $field);
            }
            $constraints[] = $queryBuilder->expr()->comparison(
                'LOWER(' . $textExpression . ')',
                'LIKE',
                'LOWER(' . $searchParam . ')',
            ) . ' ESCAPE ' . $escapeChar;
        }

        if ($constraints === []) {
            return '';
        }

        return count($constraints) === 1
            ? $constraints[0]
            : (string)$queryBuilder->expr()->or(...$constraints);
    }

    /**
     * @param array<string, mixed> $filter
     */
    private function buildExactCondition(
        QueryBuilder $queryBuilder,
        string $table,
        TcaSchema $schema,
        int $workspaceId,
        array $filter,
        mixed $value,
    ): string {
        if (!is_scalar($value) || (string)$value === '') {
            return '';
        }
        $field = is_string($filter['field'] ?? null) ? $filter['field'] : '';
        if ($field === '' || !$this->configurationService->fieldExists($table, $field)) {
            return '';
        }

        $stringValue = (string)$value;
        $parameterType = $this->configurationService->getColumnParameterType($table, $field);
        if ($parameterType === ParameterType::INTEGER) {
            if (!MathUtility::canBeInterpretedAsInteger($stringValue)) {
                return '';
            }
            $parameterValue = (int)$stringValue;
        } else {
            $parameterValue = $stringValue;
        }

        $parameter = $queryBuilder->createNamedParameter($parameterValue, $parameterType);
        if ($field === 'uid' && WorkspaceOverlaySqlUtility::isWorkspaceOverlayActive($schema, $workspaceId)) {
            return $queryBuilder->expr()->comparison(
                '(' . WorkspaceOverlaySqlUtility::getShownUidExpression($queryBuilder, $table, $schema, $workspaceId) . ')',
                ExpressionBuilder::EQ,
                $parameter,
            );
        }

        return $queryBuilder->expr()->eq($table . '.' . $field, $parameter);
    }

    /**
     * @param array<string, mixed> $filter
     */
    private function buildDateRangeCondition(
        QueryBuilder $queryBuilder,
        string $table,
        array $filter,
        mixed $value,
    ): string {
        if (!is_array($value)) {
            return '';
        }
        $field = is_string($filter['field'] ?? null) ? $filter['field'] : '';
        if ($field === '' || !$this->configurationService->fieldExists($table, $field)) {
            return '';
        }

        $from = is_scalar($value['from'] ?? null) ? trim((string)$value['from']) : '';
        $to = is_scalar($value['to'] ?? null) ? trim((string)$value['to']) : '';
        $from = $this->stateService->isValidIsoDate($from) ? $from : '';
        $to = $this->stateService->isValidIsoDate($to) ? $to : '';
        if ($from === '' && $to === '') {
            return '';
        }

        $qualifiedField = $table . '.' . $field;
        $dateKind = $this->configurationService->getDateColumnKind($table, $field);
        $parts = [];

        if ($dateKind === 'datetime') {
            if ($from !== '') {
                $parts[] = $queryBuilder->expr()->gte(
                    $qualifiedField,
                    $queryBuilder->createNamedParameter($from . ' 00:00:00', ParameterType::STRING),
                );
            }
            if ($to !== '') {
                $parts[] = $queryBuilder->expr()->lt(
                    $qualifiedField,
                    $queryBuilder->createNamedParameter($this->nextDay($to) . ' 00:00:00', ParameterType::STRING),
                );
            }
        } elseif ($dateKind === 'date') {
            if ($from !== '') {
                $parts[] = $queryBuilder->expr()->gte(
                    $qualifiedField,
                    $queryBuilder->createNamedParameter($from, ParameterType::STRING),
                );
            }
            if ($to !== '') {
                $parts[] = $queryBuilder->expr()->lte(
                    $qualifiedField,
                    $queryBuilder->createNamedParameter($to, ParameterType::STRING),
                );
            }
        } else {
            // Integer timestamp column: 0 (and NULL) means "no date" and must never match a range.
            $parts[] = $queryBuilder->expr()->neq(
                $qualifiedField,
                $queryBuilder->createNamedParameter(0, ParameterType::INTEGER),
            );
            if ($from !== '') {
                $parts[] = $queryBuilder->expr()->gte(
                    $qualifiedField,
                    $queryBuilder->createNamedParameter($this->dayStartTimestamp($from), ParameterType::INTEGER),
                );
            }
            if ($to !== '') {
                $parts[] = $queryBuilder->expr()->lt(
                    $qualifiedField,
                    $queryBuilder->createNamedParameter($this->dayStartTimestamp($this->nextDay($to)), ParameterType::INTEGER),
                );
            }
        }

        return count($parts) === 1
            ? $parts[0]
            : (string)$queryBuilder->expr()->and(...$parts);
    }

    /**
     * @param array<string, mixed> $filter
     */
    private function buildCategoryCondition(
        QueryBuilder $queryBuilder,
        string $table,
        array $filter,
        mixed $value,
    ): string {
        $categoryUids = $this->stateService->parseCategoryUids($value);
        if ($categoryUids === []) {
            return '';
        }
        $field = is_string($filter['field'] ?? null) ? $filter['field'] : '';
        if ($field === '' || !$this->configurationService->fieldExists($table, $field)) {
            return '';
        }

        // Parameters are created on the outer query builder so they are bound
        // when the EXISTS() sub-select is embedded into the outer query.
        $subQuery = $this->connectionPool->getQueryBuilderForTable('sys_category_record_mm');
        $subQuery->getRestrictions()->removeAll();
        $subQuery
            ->selectLiteral('1')
            ->from('sys_category_record_mm', 'record_filter_category_mm')
            ->where(
                $subQuery->expr()->eq(
                    'record_filter_category_mm.uid_foreign',
                    $queryBuilder->quoteIdentifier($table . '.uid'),
                ),
                $subQuery->expr()->in(
                    'record_filter_category_mm.uid_local',
                    $queryBuilder->createNamedParameter($categoryUids, ArrayParameterType::INTEGER),
                ),
                $subQuery->expr()->eq(
                    'record_filter_category_mm.tablenames',
                    $queryBuilder->createNamedParameter($table, ParameterType::STRING),
                ),
                $subQuery->expr()->eq(
                    'record_filter_category_mm.fieldname',
                    $queryBuilder->createNamedParameter($field, ParameterType::STRING),
                ),
            );

        return 'EXISTS (' . $subQuery->getSQL() . ')';
    }

    private function castSqlExpressionToText(QueryBuilder $queryBuilder, string $sqlExpression): string
    {
        $platform = $queryBuilder->getConnection()->getDatabasePlatform();
        if ($platform instanceof AbstractMySQLPlatform) {
            return sprintf('CONVERT((%s), CHAR)', $sqlExpression);
        }
        if ($platform instanceof PostgreSQLPlatform) {
            return sprintf('(%s)::text', $sqlExpression);
        }
        if ($platform instanceof SQLitePlatform) {
            return sprintf('CAST((%s) AS TEXT)', $sqlExpression);
        }

        return sprintf('CAST((%s) AS CHAR)', $sqlExpression);
    }

    private function dayStartTimestamp(string $date): int
    {
        $dateTime = \DateTimeImmutable::createFromFormat('!Y-m-d', $date, new \DateTimeZone(date_default_timezone_get()));
        return $dateTime instanceof \DateTimeImmutable ? $dateTime->getTimestamp() : 0;
    }

    private function nextDay(string $date): string
    {
        $dateTime = \DateTimeImmutable::createFromFormat('!Y-m-d', $date, new \DateTimeZone(date_default_timezone_get()));
        return $dateTime instanceof \DateTimeImmutable ? $dateTime->modify('+1 day')->format('Y-m-d') : $date;
    }

    /**
     * @return list<int>
     */
    private function getPositiveSelectedLanguageIds(ServerRequestInterface $request): array
    {
        $selected = [];
        $pageContext = $request->getAttribute('pageContext');
        if ($pageContext instanceof PageContext) {
            $selected = $pageContext->selectedLanguageIds;
        } else {
            $moduleData = $request->getAttribute('moduleData');
            if ($moduleData instanceof ModuleData && $moduleData->has('languages')) {
                $languages = $moduleData->get('languages');
                if (is_array($languages)) {
                    $selected = $languages;
                }
            }
        }

        $backendUser = $GLOBALS['BE_USER'] ?? null;

        return array_values(array_unique(array_filter(
            array_map(static fn(mixed $id): int => is_numeric($id) ? (int)$id : 0, $selected),
            static fn(int $id): bool => $id > 0
                && (!$backendUser instanceof BackendUserAuthentication || $backendUser->checkLanguageAccess($id)),
        )));
    }

    private function getCurrentWorkspaceId(): int
    {
        $workspaceId = $this->context->getPropertyFromAspect('workspace', 'id', 0);
        return is_numeric($workspaceId) ? max(0, (int)$workspaceId) : 0;
    }
}
