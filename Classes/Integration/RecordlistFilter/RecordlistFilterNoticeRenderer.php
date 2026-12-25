<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Integration\RecordlistFilter;

use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use TYPO3\CMS\Backend\Context\PageContext;
use TYPO3\CMS\Backend\Module\ModuleData;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Backend\Service\PageLanguageInformationService;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use TYPO3\CMS\Core\Imaging\IconFactory;
use TYPO3\CMS\Core\Imaging\IconSize;
use TYPO3\CMS\Core\Localization\LanguageService;
use TYPO3\CMS\Core\Schema\TcaSchemaFactory;
use TYPO3\CMS\Core\SingletonInterface;
use TYPO3\CMS\Core\Type\ContextualFeedbackSeverity;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Core\Versioning\VersionState;
use Webconsulting\RecordsListTypes\RecordList\AlternativeDatabaseRecordList;
use Webconsulting\RecordsListTypes\Service\RecordFilterProviderResolver;
use Webconsulting\RecordsListTypes\Utility\ArrayUtility;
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
        private RecordlistFilterApplyGate $applyGate,
        private TcaSchemaFactory $tcaSchemaFactory,
        private PageLanguageInformationService $pageLanguageInformationService,
        private Context $context,
        private UriBuilder $uriBuilder,
        private IconFactory $iconFactory,
        private LoggerInterface $logger = new NullLogger(),
    ) {}

    /**
     * Renders an info callout listing every listable table on the page that has
     * a saved overview filter (even when the filter matches no records), using
     * the same table visibility and record listing restrictions as the record
     * list itself (including page permissions for `pages`) while omitting only
     * recordlist_filter's saved filter conditions.
     */
    public function renderOverviewSavedFilterNotice(
        ServerRequestInterface $request,
        PageContext $pageContext,
        string $viewMode,
        ?int $resolvedPageId = null,
    ): string {
        $languageService = $this->getLanguageService();
        $backendUser = $this->getBackendUser();
        if (!$languageService instanceof LanguageService || !$backendUser instanceof BackendUserAuthentication) {
            return '';
        }

        $savedOverviewTables = $this->filterState->getTablesWithSavedOverviewFilters($backendUser);
        if ($savedOverviewTables === []) {
            return '';
        }

        $pageId = $resolvedPageId ?? $pageContext->pageId;
        $visibleByTable = $this->resolveVisibleTablesWithRecords($request, $pageContext, $savedOverviewTables, $pageId);

        $entries = [];
        foreach ($savedOverviewTables as $table) {
            if (!($visibleByTable[$table] ?? false) || !$this->tcaSchemaFactory->has($table)) {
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
     * Evaluate for each requested table whether it is listable for the current
     * user on the page AND has at least one visible record (ignoring saved
     * `recordlist_filter` rules, while honoring table/page permissions,
     * `hideTables`, languages and workspace visibility).
     *
     * Shared by the alternative views' all-tables notice and the classic List
     * view's `has-records` attribute correction in {@see RecordlistFilterRenderGate}.
     *
     * @param list<string> $tables
     * @return array<string, bool>
     */
    public function resolveVisibleTablesWithRecords(
        ServerRequestInterface $request,
        PageContext $pageContext,
        array $tables,
        ?int $resolvedPageId = null,
    ): array {
        $uniqueTables = array_values(array_unique(array_filter(
            $tables,
            static fn(string $table): bool => $table !== '',
        )));
        if ($uniqueTables === []) {
            return [];
        }

        $backendUser = $this->getBackendUser();
        if (!$backendUser instanceof BackendUserAuthentication) {
            return array_fill_keys($uniqueTables, false);
        }

        $dbList = $this->createOverviewRecordList($request, $pageContext, $backendUser, $resolvedPageId ?? $pageContext->pageId);
        $listableTables = array_flip($dbList->getTablesToRender());

        $visibility = [];
        foreach ($uniqueTables as $table) {
            $visibility[$table] = isset($listableTables[$table])
                && $this->tcaSchemaFactory->has($table)
                && $this->hasVisibleRecordsOnPage($dbList, $table);
        }

        return $visibility;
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

    private function createOverviewRecordList(
        ServerRequestInterface $request,
        PageContext $pageContext,
        BackendUserAuthentication $backendUser,
        int $pageId,
    ): AlternativeDatabaseRecordList {
        $modTSconfig = $pageContext->getModuleTsConfig('web_list');
        $requestParams = ArrayUtility::mergedRequestParameters($request);
        $searchTerm = trim(ArrayUtility::stringValue($requestParams['searchTerm'] ?? null));
        $searchLevelConfig = $modTSconfig['searchLevel'] ?? null;
        $searchLevelDefault = is_array($searchLevelConfig) && is_numeric($searchLevelConfig['default'] ?? null)
            ? (int)$searchLevelConfig['default']
            : 0;
        $searchLevels = $searchTerm !== ''
            ? ArrayUtility::intValue($requestParams['search_levels'] ?? null, $searchLevelDefault)
            : 0;

        $dbList = GeneralUtility::makeInstance(AlternativeDatabaseRecordList::class);
        $dbList->setRequest($request);
        $moduleData = $request->getAttribute('moduleData');
        if ($moduleData instanceof ModuleData) {
            $dbList->setModuleData($moduleData);
        }
        $dbList->calcPerms = $pageContext->pagePermissions;
        $dbList->hideTables = ArrayUtility::stringValue($modTSconfig['hideTables'] ?? null);
        $dbList->hideTranslations = ArrayUtility::stringValue($modTSconfig['hideTranslations'] ?? null);
        $dbList->tableTSconfigOverTCA = $this->normalizeTableTsConfigOverTca($modTSconfig);
        /** @var array<string> $pageRecord */
        $pageRecord = $pageContext->pageRecord ?? [];
        $dbList->pageRow = $pageRecord;
        $dbList->modTSconfig = $modTSconfig;

        $siteLanguages = $pageContext->site->getAvailableLanguages($backendUser, false, $pageId);
        $orphanedLanguageIds = $this->pageLanguageInformationService->getOrphanedLanguageIds(
            $pageContext->languageInformation,
            $backendUser,
        );
        $dbList->setLanguagesAllowedForUser($siteLanguages);
        $dbList->setOrphanedLanguageIds($orphanedLanguageIds);
        $dbList->start($pageId, '', 0, $searchTerm, $searchLevels);

        return $dbList;
    }

    /**
     * @param array<mixed, mixed> $modTSconfig
     * @return array<string, array<string, string>>
     */
    private function normalizeTableTsConfigOverTca(array $modTSconfig): array
    {
        $tableConfig = $modTSconfig['table'] ?? [];
        if (!is_array($tableConfig)) {
            return [];
        }

        $normalized = [];
        foreach ($tableConfig as $table => $config) {
            if (!is_string($table) || !is_array($config)) {
                continue;
            }
            $normalized[$table] = [];
            foreach ($config as $key => $value) {
                if (is_scalar($value)) {
                    $normalized[$table][(string)$key] = (string)$value;
                }
            }
        }

        return $normalized;
    }

    private function hasWorkspaceOverlaySupport(): bool
    {
        $className = self::WORKSPACE_OVERLAY_CLASS;

        return class_exists($className);
    }

    private function hasVisibleRecordsOnPage(AlternativeDatabaseRecordList $dbList, string $table): bool
    {
        if (!$this->tcaSchemaFactory->has($table)) {
            return false;
        }

        $schema = $this->tcaSchemaFactory->get($table);
        $workspaceId = $this->getCurrentWorkspaceId();

        try {
            $queryBuilder = $this->applyGate->withoutApplying(
                static fn(): QueryBuilder => $dbList->getQueryBuilder($table, ['uid'], false, 0, 0),
            );

            if (WorkspaceOverlaySqlUtility::isWorkspaceOverlayActive($schema, $workspaceId)) {
                $queryBuilder->andWhere(
                    'NOT ' . WorkspaceOverlaySqlUtility::hasVersion($queryBuilder, $table, $schema, $workspaceId, 'rlt_notice_delete', VersionState::DELETE_PLACEHOLDER),
                );
            }

            $count = $queryBuilder->count('*')->executeQuery()->fetchOne();

            return is_numeric($count) && (int)$count > 0;
        } catch (\Throwable $exception) {
            $this->logger->warning('Failed to check visible records on page for saved filter notice', [
                'table' => $table,
                'workspaceId' => $workspaceId,
                'exception' => $exception,
            ]);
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
