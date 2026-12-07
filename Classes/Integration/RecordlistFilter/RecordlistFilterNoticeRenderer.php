<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Integration\RecordlistFilter;

use Doctrine\DBAL\ParameterType;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\Database\Query\Restriction\WorkspaceRestriction;
use TYPO3\CMS\Core\Imaging\IconFactory;
use TYPO3\CMS\Core\Imaging\IconSize;
use TYPO3\CMS\Core\Localization\LanguageService;
use TYPO3\CMS\Core\Schema\TcaSchemaFactory;
use TYPO3\CMS\Core\SingletonInterface;
use TYPO3\CMS\Core\Type\ContextualFeedbackSeverity;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Core\Versioning\VersionState;
use Webconsulting\RecordsListTypes\Service\RecordFilterProviderResolver;
use Webconsulting\RecordsListTypes\Utility\WorkspaceOverlaySqlUtility;

/**
 * Renders Core callout notices for the georgringer/recordlist-filter provider:
 * - tables with saved overview filters in multi-table alternative views;
 * - workspace limitation notice while the installed package lacks workspace overlay support.
 */
final readonly class RecordlistFilterNoticeRenderer implements SingletonInterface
{
    private const string WORKSPACE_OVERLAY_CLASS = 'GeorgRinger\\RecordlistFilter\\Filter\\WorkspaceOverlay';

    public function __construct(
        private RecordFilterProviderResolver $providerResolver,
        private RecordlistFilterState $filterState,
        private TcaSchemaFactory $tcaSchemaFactory,
        private ConnectionPool $connectionPool,
        private Context $context,
        private UriBuilder $uriBuilder,
        private IconFactory $iconFactory,
    ) {}

    /**
     * Renders an info callout listing every readable table on the page that has
     * a saved overview filter (even when the filter matches no records), with
     * links to the table's single-table view in the same view mode.
     */
    public function renderOverviewSavedFilterNotice(int $pageId, string $viewMode): string
    {
        $languageService = $this->getLanguageService();
        $backendUser = $this->getBackendUser();
        if (!$languageService instanceof LanguageService || !$backendUser instanceof BackendUserAuthentication) {
            return '';
        }

        $entries = [];
        foreach ($this->filterState->getTablesWithSavedOverviewFilters($backendUser) as $table) {
            if (!$backendUser->check('tables_select', $table)) {
                continue;
            }
            if (!$this->tcaSchemaFactory->has($table)) {
                continue;
            }
            if (!$this->hasRecordsOnPage($table, $pageId)) {
                continue;
            }

            $title = $this->tcaSchemaFactory->get($table)->getTitle($languageService->sL(...));
            $label = $title !== '' ? $title : $table;
            $url = (string)$this->uriBuilder->buildUriFromRoute('records', [
                'id' => $pageId,
                'table' => $table,
                'displayMode' => $viewMode,
            ]);
            $entries[] = [
                'table' => $table,
                'label' => $label,
                'url' => $url,
            ];
        }

        if ($entries === []) {
            return '';
        }

        $title = $languageService->sL('records_list_types.messages:filter.provider.recordlistFilter.overviewNotice.title');
        $intro = (string)($languageService->translate(
            'filter.provider.recordlistFilter.overviewNotice.body',
            'records_list_types.messages',
            ['count' => count($entries)],
        ) ?? '');

        $listItems = '';
        foreach ($entries as $entry) {
            $listItems .= '<li><a href="' . htmlspecialchars($entry['url'], ENT_QUOTES | ENT_HTML5) . '"'
                . ' data-records-list-types-saved-filter-table="' . htmlspecialchars($entry['table'], ENT_QUOTES | ENT_HTML5) . '">'
                . htmlspecialchars($entry['label'], ENT_QUOTES | ENT_HTML5)
                . '</a></li>';
        }

        $body = '<p class="mb-1">' . htmlspecialchars($intro, ENT_QUOTES | ENT_HTML5) . '</p>'
            . '<ul class="mb-0">' . $listItems . '</ul>';

        return $this->renderCallout(
            ContextualFeedbackSeverity::INFO,
            $title,
            $body,
            'saved-filters',
        );
    }

    /**
     * Renders a warning callout in workspaces when recordlist_filter lacks
     * workspace overlay support and a saved filter is in effect for the request.
     */
    public function renderWorkspaceNotice(int $pageId, string $selectedTable): string
    {
        if ($this->getCurrentWorkspaceId() <= 0) {
            return '';
        }
        if (!$this->providerResolver->shouldShowWorkspaceNotice($pageId)) {
            return '';
        }
        if ($this->hasWorkspaceOverlaySupport()) {
            return '';
        }
        if (!$this->filterState->hasEffectiveSavedFilterForRequest($selectedTable)) {
            return '';
        }

        $languageService = $this->getLanguageService();
        if (!$languageService instanceof LanguageService) {
            return '';
        }

        $title = $languageService->sL('records_list_types.messages:filter.provider.recordlistFilter.workspaceNotice.title');
        $body = htmlspecialchars(
            $languageService->sL('records_list_types.messages:filter.provider.recordlistFilter.workspaceNotice.body'),
            ENT_QUOTES | ENT_HTML5,
        );

        return $this->renderCallout(
            ContextualFeedbackSeverity::WARNING,
            $title,
            $body,
            'workspace',
        );
    }

    private function hasWorkspaceOverlaySupport(): bool
    {
        $className = self::WORKSPACE_OVERLAY_CLASS;

        return class_exists($className);
    }

    private function hasRecordsOnPage(string $table, int $pageId): bool
    {
        if (!$this->tcaSchemaFactory->has($table)) {
            return false;
        }

        $schema = $this->tcaSchemaFactory->get($table);
        $workspaceId = $this->getCurrentWorkspaceId();

        try {
            $queryBuilder = $this->connectionPool->getQueryBuilderForTable($table);
            $queryBuilder->getRestrictions()
                ->removeAll()
                ->add(GeneralUtility::makeInstance(DeletedRestriction::class))
                ->add(GeneralUtility::makeInstance(WorkspaceRestriction::class, $workspaceId));

            $queryBuilder
                ->count('uid')
                ->from($table)
                ->where($queryBuilder->expr()->eq('pid', $queryBuilder->createNamedParameter($pageId, ParameterType::INTEGER)));

            if (WorkspaceOverlaySqlUtility::isWorkspaceOverlayActive($schema, $workspaceId)) {
                $queryBuilder->andWhere(
                    'NOT ' . WorkspaceOverlaySqlUtility::hasMovePointer($queryBuilder, $table, $schema, $workspaceId, 'rlt_notice_move'),
                );
                $queryBuilder->andWhere(
                    'NOT ' . WorkspaceOverlaySqlUtility::hasVersion($queryBuilder, $table, $schema, $workspaceId, 'rlt_notice_delete', VersionState::DELETE_PLACEHOLDER),
                );
            }

            $count = $queryBuilder->executeQuery()->fetchOne();

            return is_numeric($count) && (int)$count > 0;
        } catch (\Throwable) {
            return false;
        }
    }

    private function renderCallout(
        ContextualFeedbackSeverity $severity,
        string $title,
        string $bodyHtml,
        string $noticeType,
    ): string {
        $icon = $this->iconFactory->getIcon($severity->getIconIdentifier(), IconSize::SMALL)->render();
        $titleHtml = $title !== ''
            ? '<div class="callout-title">' . htmlspecialchars($title, ENT_QUOTES | ENT_HTML5) . '</div>'
            : '';

        return '<div class="callout callout-' . htmlspecialchars($severity->getCssClass(), ENT_QUOTES | ENT_HTML5) . '"'
            . ' data-records-list-types-notice="' . htmlspecialchars($noticeType, ENT_QUOTES | ENT_HTML5) . '">'
            . '<div class="callout-icon"><span class="icon-emphasized">' . $icon . '</span></div>'
            . '<div class="callout-content">'
            . $titleHtml
            . '<div class="callout-body">' . $bodyHtml . '</div>'
            . '</div>'
            . '</div>';
    }

    private function getCurrentWorkspaceId(): int
    {
        $workspaceId = $this->context->getPropertyFromAspect('workspace', 'id', 0);

        return is_numeric($workspaceId) ? max(0, (int)$workspaceId) : 0;
    }

    private function getBackendUser(): ?BackendUserAuthentication
    {
        $user = $GLOBALS['BE_USER'] ?? null;

        return $user instanceof BackendUserAuthentication ? $user : null;
    }

    private function getLanguageService(): ?LanguageService
    {
        $lang = $GLOBALS['LANG'] ?? null;

        return $lang instanceof LanguageService ? $lang : null;
    }
}
