<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Utility;

use Doctrine\DBAL\ArrayParameterType;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use TYPO3\CMS\Core\Schema\Capability\TcaSchemaCapability;
use TYPO3\CMS\Core\Schema\TcaSchema;
use TYPO3\CMS\Core\Versioning\VersionState;

/**
 * Builds overlay-aware SQL fragments for workspace-aware and translatable tables.
 */
final class WorkspaceOverlaySqlUtility
{
    public static function isWorkspaceOverlayActive(TcaSchema $schema, int $workspaceId): bool
    {
        return $workspaceId > 0 && $schema->isWorkspaceAware();
    }

    /**
     * @return list<string>
     */
    public static function getNotDeletedConditions(
        QueryBuilder $queryBuilder,
        TcaSchema $schema,
        string $tableOrAlias,
    ): array {
        if (!$schema->hasCapability(TcaSchemaCapability::SoftDelete)) {
            return [];
        }

        $deletedField = $schema->getCapability(TcaSchemaCapability::SoftDelete)->getFieldName();

        return [$queryBuilder->expr()->eq($tableOrAlias . '.' . $deletedField, 0)];
    }

    public static function hasVersion(
        QueryBuilder $queryBuilder,
        string $table,
        TcaSchema $schema,
        int $workspaceId,
        string $alias = 'record_filter_version',
        ?VersionState $state = null,
    ): string {
        $expr = $queryBuilder->expr();
        $conditions = [
            $expr->eq($alias . '.t3ver_oid', $queryBuilder->quoteIdentifier($table . '.uid')),
            $expr->eq($alias . '.t3ver_wsid', $workspaceId),
            ...self::getNotDeletedConditions($queryBuilder, $schema, $alias),
        ];
        if ($state !== null) {
            $conditions[] = $expr->eq($alias . '.t3ver_state', $state->value);
        }

        return 'EXISTS (SELECT 1 FROM ' . $queryBuilder->quoteIdentifier($table) . ' ' . $queryBuilder->quoteIdentifier($alias)
            . ' WHERE ' . $expr->and(...$conditions) . ')';
    }

    public static function hasMovePointer(
        QueryBuilder $queryBuilder,
        string $table,
        TcaSchema $schema,
        int $workspaceId,
        string $alias = 'record_filter_move',
    ): string {
        return self::hasVersion($queryBuilder, $table, $schema, $workspaceId, $alias, VersionState::MOVE_POINTER);
    }

    /**
     * The uid the record list shows a row under: versions that modify or mark
     * deletion are shown under their live uid; new records and move pointers
     * are shown under their own uid.
     */
    public static function getShownUidExpression(
        QueryBuilder $queryBuilder,
        string $table,
        TcaSchema $schema,
        int $workspaceId,
    ): string {
        $uid = $queryBuilder->quoteIdentifier($table . '.uid');
        if (!self::isWorkspaceOverlayActive($schema, $workspaceId)) {
            return $uid;
        }

        $liveUid = $queryBuilder->quoteIdentifier($table . '.t3ver_oid');
        $state = $queryBuilder->quoteIdentifier($table . '.t3ver_state');

        return 'CASE WHEN ' . $liveUid . ' > 0 AND ' . $state . ' <> ' . VersionState::MOVE_POINTER->value
            . ' THEN ' . $liveUid . ' ELSE ' . $uid . ' END';
    }

    /**
     * The live uid that connected translations and foreign references point to.
     */
    public static function getLiveUidExpression(
        QueryBuilder $queryBuilder,
        string $table,
        TcaSchema $schema,
        int $workspaceId,
    ): string {
        $uid = $queryBuilder->quoteIdentifier($table . '.uid');
        if (!self::isWorkspaceOverlayActive($schema, $workspaceId)) {
            return $uid;
        }

        $liveUid = $queryBuilder->quoteIdentifier($table . '.t3ver_oid');

        return 'CASE WHEN ' . $liveUid . ' > 0 THEN ' . $liveUid . ' ELSE ' . $uid . ' END';
    }

    /**
     * Wraps a table-level condition so it decides by the row shown in the workspace.
     *
     * Conditions must reference columns unqualified or qualified with $table (never
     * an alias of the outer query), because the version sub-select reuses $condition
     * verbatim against $table. Versions are correlated by t3ver_oid and workspace
     * without pid narrowing, because a version's pid can differ from its live row.
     */
    public static function wrapConditionForShownRow(
        QueryBuilder $queryBuilder,
        string $table,
        TcaSchema $schema,
        int $workspaceId,
        string $condition,
    ): string {
        if (!self::isWorkspaceOverlayActive($schema, $workspaceId)) {
            return $condition;
        }

        $expr = $queryBuilder->expr();
        $versionConditions = [
            $expr->eq($table . '.t3ver_wsid', $workspaceId),
            $expr->gt($table . '.t3ver_oid', 0),
            $expr->neq($table . '.t3ver_state', VersionState::MOVE_POINTER->value),
            ...self::getNotDeletedConditions($queryBuilder, $schema, $table),
            $condition,
        ];

        return (string)$expr->or(
            $expr->and('NOT ' . self::hasVersion($queryBuilder, $table, $schema, $workspaceId), $condition),
            $queryBuilder->quoteIdentifier($table . '.uid')
                . ' IN (SELECT ' . $queryBuilder->quoteIdentifier($table . '.t3ver_oid')
                . ' FROM ' . $queryBuilder->quoteIdentifier($table)
                . ' WHERE ' . $expr->and(...$versionConditions) . ')',
        );
    }

    /**
     * Matches default-language records that have a connected translation in one
     * of the selected permitted languages satisfying $overlayCondition.
     *
     * @param list<int> $translationLanguageIds Positive language ids (> 0)
     */
    public static function buildTranslationCondition(
        QueryBuilder $queryBuilder,
        string $table,
        TcaSchema $schema,
        int $workspaceId,
        array $translationLanguageIds,
        string $overlayCondition,
    ): string {
        if ($table === 'pages' || !$schema->isLanguageAware() || $translationLanguageIds === []) {
            return '';
        }

        $languageCapability = $schema->getCapability(TcaSchemaCapability::Language);
        $languageField = $languageCapability->getLanguageField()->getName();
        $origPointerField = $languageCapability->getTranslationOriginPointerField()->getName();
        $expr = $queryBuilder->expr();

        $innerConditions = [
            $expr->gt($table . '.' . $origPointerField, 0),
            $expr->in(
                $table . '.' . $languageField,
                $queryBuilder->createNamedParameter($translationLanguageIds, ArrayParameterType::INTEGER),
            ),
            ...self::getNotDeletedConditions($queryBuilder, $schema, $table),
        ];
        if ($schema->isWorkspaceAware()) {
            $innerConditions[] = $workspaceId === 0
                ? $expr->eq($table . '.t3ver_wsid', 0)
                : $expr->in($table . '.t3ver_wsid', [0, $workspaceId]);
            $innerConditions[] = $expr->or(
                $expr->eq($table . '.t3ver_oid', 0),
                $expr->eq($table . '.t3ver_state', VersionState::MOVE_POINTER->value),
            );
        }
        $innerConditions[] = $overlayCondition;

        $translationMatch = self::getLiveUidExpression($queryBuilder, $table, $schema, $workspaceId)
            . ' IN (SELECT ' . $queryBuilder->quoteIdentifier($table . '.' . $origPointerField)
            . ' FROM ' . $queryBuilder->quoteIdentifier($table)
            . ' WHERE ' . $expr->and(...$innerConditions) . ')';

        if (self::isWorkspaceOverlayActive($schema, $workspaceId)) {
            return (string)$expr->and(
                'NOT ' . self::hasMovePointer($queryBuilder, $table, $schema, $workspaceId, 'record_filter_trans_move'),
                $translationMatch,
            );
        }

        return $translationMatch;
    }

    /**
     * Builds an ORDER BY expression that reads the workspace version's field
     * value when a non-moved version exists (preserving NULL values set in the
     * version instead of falling back via COALESCE), and uses shownUid for uid.
     */
    public static function buildOverlayOrderByExpression(
        QueryBuilder $queryBuilder,
        string $table,
        TcaSchema $schema,
        int $workspaceId,
        string $sortField,
    ): string {
        if ($sortField === 'uid') {
            return self::getShownUidExpression($queryBuilder, $table, $schema, $workspaceId);
        }

        $quotedOuterField = $queryBuilder->quoteIdentifier($table . '.' . $sortField);
        if (!self::isWorkspaceOverlayActive($schema, $workspaceId)) {
            return $quotedOuterField;
        }

        $existsAlias = 'record_filter_sort_exists';
        $valueAlias = 'record_filter_sort_value';
        $expr = $queryBuilder->expr();

        $existsConditions = [
            $expr->eq($existsAlias . '.t3ver_oid', $queryBuilder->quoteIdentifier($table . '.uid')),
            $expr->eq($existsAlias . '.t3ver_wsid', $workspaceId),
            $expr->neq($existsAlias . '.t3ver_state', VersionState::MOVE_POINTER->value),
            ...self::getNotDeletedConditions($queryBuilder, $schema, $existsAlias),
        ];
        $valueConditions = [
            $expr->eq($valueAlias . '.t3ver_oid', $queryBuilder->quoteIdentifier($table . '.uid')),
            $expr->eq($valueAlias . '.t3ver_wsid', $workspaceId),
            $expr->neq($valueAlias . '.t3ver_state', VersionState::MOVE_POINTER->value),
            ...self::getNotDeletedConditions($queryBuilder, $schema, $valueAlias),
        ];

        return 'CASE WHEN EXISTS (SELECT 1 FROM ' . $queryBuilder->quoteIdentifier($table) . ' ' . $queryBuilder->quoteIdentifier($existsAlias)
            . ' WHERE ' . $expr->and(...$existsConditions) . ')'
            . ' THEN (SELECT ' . $queryBuilder->quoteIdentifier($valueAlias . '.' . $sortField)
            . ' FROM ' . $queryBuilder->quoteIdentifier($table) . ' ' . $queryBuilder->quoteIdentifier($valueAlias)
            . ' WHERE ' . $expr->and(...$valueConditions) . ' LIMIT 1)'
            . ' ELSE ' . $quotedOuterField . ' END';
    }

    /**
     * Restricts a query to the effective rows shown in a workspace (live rows
     * without a version in W, plus versions/new/moved rows of W excluding delete
     * placeholders).
     */
    public static function buildShownRecordsCondition(
        QueryBuilder $queryBuilder,
        string $table,
        TcaSchema $schema,
        int $workspaceId,
    ): string {
        $expr = $queryBuilder->expr();

        return (string)$expr->or(
            $expr->and(
                $expr->eq($table . '.t3ver_wsid', 0),
                $expr->eq($table . '.t3ver_oid', 0),
                'NOT ' . self::hasVersion($queryBuilder, $table, $schema, $workspaceId),
            ),
            $expr->and(
                $expr->eq($table . '.t3ver_wsid', $workspaceId),
                $expr->neq($table . '.t3ver_state', VersionState::DELETE_PLACEHOLDER->value),
            ),
        );
    }
}
