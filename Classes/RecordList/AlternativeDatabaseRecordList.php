<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\RecordList;

use TYPO3\CMS\Backend\RecordList\DatabaseRecordList;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Database\Query\Expression\ExpressionBuilder;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use TYPO3\CMS\Core\Database\Query\QueryHelper;
use TYPO3\CMS\Core\Schema\Capability\TcaSchemaCapability;
use TYPO3\CMS\Core\Schema\TcaSchema;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Core\Utility\MathUtility;
use Webconsulting\RecordsListTypes\Service\RecordFieldPermissionService;
use Webconsulting\RecordsListTypes\Utility\WorkspaceOverlaySqlUtility;

/**
 * Exposes Core's table selection, header actions and overlay-aware SQL search,
 * counting and sorting to the alternative view renderers.
 */
final class AlternativeDatabaseRecordList extends DatabaseRecordList
{
    /**
     * @return list<string>
     */
    #[\Override]
    public function getTablesToRender(): array
    {
        return array_values(array_filter(parent::getTablesToRender(), is_string(...)));
    }

    /**
     * @param array<mixed> $currentIdList
     */
    #[\Override]
    public function renderMultiRecordSelectionActions(string $table, array $currentIdList): string
    {
        return parent::renderMultiRecordSelectionActions($table, $currentIdList);
    }

    /**
     * @return array<string, string>
     */
    public function getTableActions(string $table, int $recordCount, bool $singleTable): array
    {
        return [
            'newRecordButton' => $this->createActionButtonNewRecord($table)?->render() ?? '',
            'downloadButton' => $this->createActionButtonDownload($table, $recordCount)?->render() ?? '',
            'columnSelectorButton' => $this->createActionButtonColumnSelector($table)?->render() ?? '',
            'collapseButton' => $singleTable ? '' : ($this->createActionButtonCollapse($table)?->render() ?? ''),
        ];
    }

    /**
     * @param string[] $fields
     */
    #[\Override]
    public function getQueryBuilder(
        string $table,
        array $fields = ['*'],
        bool $addSorting = true,
        int $firstResult = 0,
        int $maxResult = 0,
    ): QueryBuilder {
        $queryBuilder = parent::getQueryBuilder($table, $fields, $addSorting, $firstResult, $maxResult);

        if (!$this->tcaSchemaFactory->has($table)) {
            return $queryBuilder;
        }

        $schema = $this->tcaSchemaFactory->get($table);
        $workspaceId = $this->getCurrentWorkspaceId();

        // In a workspace, exclude live rows that have a move pointer in this
        // workspace: the move pointer row represents the record (on its new
        // page or the same one), so counting and paging agree with what is shown.
        if (WorkspaceOverlaySqlUtility::isWorkspaceOverlayActive($schema, $workspaceId)) {
            $queryBuilder->andWhere(
                'NOT ' . WorkspaceOverlaySqlUtility::hasMovePointer($queryBuilder, $table, $schema, $workspaceId),
            );
        }

        // Alternative views nest subpage translations under their default-language
        // page row; keep the top-level query and count to default-language rows.
        if ($table === 'pages' && !$this->showOnlyTranslatedRecords && $schema->isLanguageAware()) {
            $origPointerField = $schema->getCapability(TcaSchemaCapability::Language)->getTranslationOriginPointerField()->getName();
            $queryBuilder->andWhere($queryBuilder->expr()->eq($table . '.' . $origPointerField, 0));
        }

        // Make explicit and default sorting overlay-aware in workspaces, with a
        // deterministic shownUid tie-breaker before LIMIT/OFFSET.
        if ($addSorting && WorkspaceOverlaySqlUtility::isWorkspaceOverlayActive($schema, $workspaceId)) {
            $this->applyWorkspaceOverlayOrderBy($queryBuilder, $table, $schema, $workspaceId);
        }

        return $queryBuilder;
    }

    /**
     * In a workspace, evaluates Core's direct search constraints against the
     * overlaid workspace rows, evaluates connected translations separately at
     * the outer level, and matches numeric terms against shownUid at the outer
     * level (so a version is never matched by its physical version uid).
     */
    #[\Override]
    protected function makeSearchString(string $table, int $currentPid, QueryBuilder $queryBuilder): string
    {
        if ($this->searchString === '') {
            return '';
        }

        $workspaceId = $this->getCurrentWorkspaceId();
        if (!$this->tcaSchemaFactory->has($table)) {
            return (string)parent::makeSearchString($table, $currentPid, $queryBuilder);
        }

        $schema = $this->tcaSchemaFactory->get($table);
        if (!WorkspaceOverlaySqlUtility::isWorkspaceOverlayActive($schema, $workspaceId)) {
            return (string)parent::makeSearchString($table, $currentPid, $queryBuilder);
        }

        $constraints = $this->makeSearchConstraints($table, $table, $currentPid, $queryBuilder);
        $uidMatch = '';
        if (MathUtility::canBeInterpretedAsInteger($this->searchString)) {
            $intSearch = (int)$this->searchString;
            $expectedRawUidConstraint = $queryBuilder->expr()->eq($table . '.uid', $intSearch);
            $constraints = array_values(array_filter(
                $constraints,
                static fn(string $constraint): bool => $constraint !== $expectedRawUidConstraint,
            ));
            $uidMatch = $queryBuilder->expr()->comparison(
                '(' . WorkspaceOverlaySqlUtility::getShownUidExpression($queryBuilder, $table, $schema, $workspaceId) . ')',
                ExpressionBuilder::EQ,
                $intSearch,
            );
        }

        $parts = [];
        if ($constraints !== []) {
            $directRaw = (string)$queryBuilder->expr()->or(...$constraints);
            $directOverlay = WorkspaceOverlaySqlUtility::wrapConditionForShownRow(
                $queryBuilder,
                $table,
                $schema,
                $workspaceId,
                $directRaw,
            );
            $parts[] = $directOverlay;

            if ($table !== 'pages'
                && $schema->isLanguageAware()
                && $this->hideTranslations !== '*'
                && !GeneralUtility::inList($this->hideTranslations, $table)
            ) {
                $backendUser = $this->getBackendUserAuthentication();
                $translationLanguageIds = array_values(array_unique(array_filter(
                    array_map(static fn(mixed $id): int => is_numeric($id) ? (int)$id : 0, $this->getSelectedLanguageIds()),
                    static fn(int $id): bool => $id > 0 && $backendUser->checkLanguageAccess($id),
                )));
                if ($translationLanguageIds !== []) {
                    $translationCondition = WorkspaceOverlaySqlUtility::buildTranslationCondition(
                        $queryBuilder,
                        $table,
                        $schema,
                        $workspaceId,
                        $translationLanguageIds,
                        $directOverlay,
                    );
                    if ($translationCondition !== '') {
                        $parts[] = $translationCondition;
                    }
                }
            }
        }

        if ($uidMatch !== '') {
            $parts[] = $uidMatch;
        }

        if ($parts === []) {
            return '0=1';
        }

        return count($parts) === 1
            ? $parts[0]
            : (string)$queryBuilder->expr()->or(...$parts);
    }

    private function applyWorkspaceOverlayOrderBy(
        QueryBuilder $queryBuilder,
        string $table,
        TcaSchema $schema,
        int $workspaceId,
    ): void {
        $allowedFields = BackendUtility::getAllowedFieldsForTable($table, false);
        $orderBys = [];

        if ($this->sortField !== ''
            && in_array($this->sortField, $allowedFields, true)
            && $this->isSortFieldReadableForUser($table, $this->sortField, $schema)
        ) {
            $orderBys[] = [$this->sortField, $this->sortRev ? 'DESC' : 'ASC'];
        } else {
            if ($schema->hasCapability(TcaSchemaCapability::SortByField)) {
                $orderBySpec = $schema->getCapability(TcaSchemaCapability::SortByField)->getFieldName();
            } elseif ($schema->hasCapability(TcaSchemaCapability::DefaultSorting)) {
                $rawDefaultSort = $schema->getCapability(TcaSchemaCapability::DefaultSorting)->getValue();
                $orderBySpec = is_scalar($rawDefaultSort) ? (string)$rawDefaultSort : '';
            } else {
                $orderBySpec = '';
            }
            foreach (QueryHelper::parseOrderBy($orderBySpec) as $parsedOrderBy) {
                $fieldName = $parsedOrderBy[0];
                $direction = strtoupper((string)($parsedOrderBy[1] ?? 'ASC')) === 'DESC' ? 'DESC' : 'ASC';
                if ($fieldName !== '') {
                    $orderBys[] = [$fieldName, $direction];
                }
            }
        }

        $concreteQueryBuilder = $queryBuilder->getConcreteQueryBuilder();
        $concreteQueryBuilder->resetOrderBy();

        $sortedByUid = false;
        foreach ($orderBys as [$fieldName, $direction]) {
            if ($fieldName === 'uid') {
                $sortedByUid = true;
            }
            $concreteQueryBuilder->addOrderBy(
                WorkspaceOverlaySqlUtility::buildOverlayOrderByExpression(
                    $queryBuilder,
                    $table,
                    $schema,
                    $workspaceId,
                    $fieldName,
                ),
                $direction,
            );
        }

        if (!$sortedByUid) {
            $concreteQueryBuilder->addOrderBy(
                WorkspaceOverlaySqlUtility::getShownUidExpression($queryBuilder, $table, $schema, $workspaceId),
                'ASC',
            );
        }
    }

    private function isSortFieldReadableForUser(string $table, string $field, TcaSchema $schema): bool
    {
        $fieldPermissionService = GeneralUtility::makeInstance(RecordFieldPermissionService::class);
        if (!$fieldPermissionService->canUserReadTable($table)) {
            return false;
        }
        if ($field === 'uid') {
            return true;
        }
        if ($schema->hasCapability(TcaSchemaCapability::SortByField)
            && $schema->getCapability(TcaSchemaCapability::SortByField)->getFieldName() === $field
        ) {
            return true;
        }
        if ($schema->hasCapability(TcaSchemaCapability::Label)
            && $schema->getCapability(TcaSchemaCapability::Label)->getPrimaryFieldName() === $field
        ) {
            return true;
        }
        if ($fieldPermissionService->isPasswordField($table, $field)
            || $fieldPermissionService->isNonDisplayableFieldType($table, $field)
            || $fieldPermissionService->isCompositeOrInternalField($table, $field)
        ) {
            return false;
        }

        return $fieldPermissionService->canUserReadField($table, $field);
    }

    private function getCurrentWorkspaceId(): int
    {
        $workspaceId = GeneralUtility::makeInstance(Context::class)->getPropertyFromAspect('workspace', 'id', 0);
        return is_numeric($workspaceId) ? max(0, (int)$workspaceId) : 0;
    }
}
