<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Service;

use TYPO3\CMS\Backend\Context\PageContext;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\SingletonInterface;
use TYPO3\CMS\Core\Type\Bitmask\Permission;
use TYPO3\CMS\Core\Versioning\VersionState;

/**
 * Shared resolution of the canonical live page UID a backend request targets,
 * enforcing page-show permissions, web mounts, and workspace ownership.
 *
 * Rejects physical page version rows belonging to another workspace (which
 * `BackendUtility::readPageAccess()` and `PageContext::isAccessible()` accept
 * because they skip workspace overlay in LIVE and map web-mount checks through
 * `t3ver_oid`), as well as workspace delete placeholders.
 */
final readonly class PageAccessResolver implements SingletonInterface
{
    /**
     * Verify that the user can access `$pageId` in their active workspace and
     * return the canonical live page UID (or the version UID for a new
     * workspace-only page without a live counterpart). Returns `null` when the
     * page is inaccessible or belongs to another workspace.
     */
    public function resolveAccessibleLivePageId(
        int $pageId,
        ?BackendUserAuthentication $backendUser = null,
    ): ?int {
        $resolvedUser = $backendUser ?? $this->getBackendUser();
        if (!$resolvedUser instanceof BackendUserAuthentication) {
            return null;
        }
        if ($pageId < 0) {
            return null;
        }
        if ($pageId === 0) {
            return $resolvedUser->isAdmin() ? 0 : null;
        }

        $permsClause = $resolvedUser->getPagePermsClause(Permission::PAGE_SHOW);
        $pageRecord = BackendUtility::readPageAccess($pageId, $permsClause);
        if (!is_array($pageRecord)) {
            return null;
        }

        if (!(new Permission($resolvedUser->calcPerms($pageRecord)))->showPagePermissionIsGranted()) {
            return null;
        }

        $recordWorkspaceId = (int)($pageRecord['t3ver_wsid'] ?? 0);
        if ($recordWorkspaceId !== 0 && $recordWorkspaceId !== $resolvedUser->workspace) {
            return null;
        }

        if (VersionState::tryFrom((int)($pageRecord['t3ver_state'] ?? 0)) === VersionState::DELETE_PLACEHOLDER) {
            return null;
        }

        $livePageId = (int)($pageRecord['t3ver_oid'] ?? 0);
        if ($livePageId > 0) {
            if ($livePageId !== $pageId) {
                $livePageRecord = BackendUtility::readPageAccess($livePageId, $permsClause);
                if (
                    !is_array($livePageRecord)
                    || !(new Permission($resolvedUser->calcPerms($livePageRecord)))->showPagePermissionIsGranted()
                    || VersionState::tryFrom((int)($livePageRecord['t3ver_state'] ?? 0)) === VersionState::DELETE_PLACEHOLDER
                ) {
                    return null;
                }
            }

            return $livePageId;
        }

        $resolvedUid = (int)($pageRecord['uid'] ?? 0);

        return $resolvedUid > 0 ? $resolvedUid : null;
    }

    public function resolveAccessibleLivePageIdFromPageContext(
        mixed $pageContext,
        ?BackendUserAuthentication $backendUser = null,
    ): ?int {
        if (!$pageContext instanceof PageContext || !$pageContext->isAccessible()) {
            return null;
        }

        return $this->resolveAccessibleLivePageId($pageContext->pageId, $backendUser);
    }

    private function getBackendUser(): ?BackendUserAuthentication
    {
        $user = $GLOBALS['BE_USER'] ?? null;

        return $user instanceof BackendUserAuthentication ? $user : null;
    }
}
