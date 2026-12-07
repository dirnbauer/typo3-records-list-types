<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Service;

use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Backend\Context\PageContext;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\SingletonInterface;
use TYPO3\CMS\Core\Type\Bitmask\Permission;
use TYPO3\CMS\Core\Versioning\VersionState;
use Webconsulting\RecordsListTypes\Utility\ArrayUtility;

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

    /**
     * The page whose settings apply to the list this request shows: an
     * accessible page, or page 0 for a search from the root. The Records module
     * lists such search results for every user (within their mounts), so what
     * only narrows that list, like this extension's own filters, applies there
     * as well. Anything that shows data of its own must keep asking for an
     * accessible page.
     */
    public function resolveListPageId(
        ServerRequestInterface $request,
        ?BackendUserAuthentication $backendUser = null,
    ): ?int {
        $pageContext = $request->getAttribute('pageContext');
        if (!$pageContext instanceof PageContext) {
            // Core's record download has no page context; it exports a search
            // from the root under the same condition as the module lists it.
            return $this->isDownloadOfSearchFromRoot($request) ? 0 : null;
        }

        $resolvedPageId = $this->resolveAccessibleLivePageIdFromPageContext($pageContext, $backendUser);
        if ($resolvedPageId !== null) {
            return $resolvedPageId;
        }

        return $pageContext->pageId === 0 && $this->isSearchFromRoot($request, $pageContext) ? 0 : null;
    }

    /**
     * Mirrors RecordListDownloadController::handleDownloadRequest(): page 0 is
     * exported when a search string and a search depth are given.
     */
    private function isDownloadOfSearchFromRoot(ServerRequestInterface $request): bool
    {
        $body = $request->getParsedBody();
        if (!is_array($body) || ArrayUtility::intValue($body['id'] ?? null) !== 0) {
            return false;
        }
        if (ArrayUtility::stringValue($body['searchString'] ?? null) === '') {
            return false;
        }

        $searchLevelDefault = 0;
        $searchLevelConfig = ArrayUtility::arrayPath(BackendUtility::getPagesTSconfig(0), ['mod.', 'web_list.', 'searchLevel.']);
        if (is_numeric($searchLevelConfig['default'] ?? null)) {
            $searchLevelDefault = (int)$searchLevelConfig['default'];
        }

        return ArrayUtility::intValue($body['searchLevels'] ?? null, $searchLevelDefault) !== 0;
    }

    /**
     * Mirrors the condition under which core's and this extension's Records
     * module controller list records for page 0.
     */
    private function isSearchFromRoot(ServerRequestInterface $request, PageContext $pageContext): bool
    {
        $parameters = ArrayUtility::mergedRequestParameters($request);
        if (trim(ArrayUtility::stringValue($parameters['searchTerm'] ?? null)) === '') {
            return false;
        }

        $searchLevelDefault = 0;
        $searchLevelConfig = $pageContext->getModuleTsConfig('web_list')['searchLevel'] ?? null;
        if (is_array($searchLevelConfig) && is_numeric($searchLevelConfig['default'] ?? null)) {
            $searchLevelDefault = (int)$searchLevelConfig['default'];
        }

        return ArrayUtility::intValue($parameters['search_levels'] ?? null, $searchLevelDefault) !== 0;
    }

    private function getBackendUser(): ?BackendUserAuthentication
    {
        $user = $GLOBALS['BE_USER'] ?? null;

        return $user instanceof BackendUserAuthentication ? $user : null;
    }
}
