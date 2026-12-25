<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Controller;

use Doctrine\DBAL\ParameterType;
use Override;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Backend\Clipboard\Clipboard;
use TYPO3\CMS\Backend\Context\PageContext;
use TYPO3\CMS\Backend\Context\PageContextFactory;
use TYPO3\CMS\Backend\Controller\Event\RenderAdditionalContentToRecordListEvent;
use TYPO3\CMS\Backend\Controller\RecordListController as CoreRecordListController;
use TYPO3\CMS\Backend\Module\ModuleData;
use TYPO3\CMS\Backend\RecordList\DatabaseRecordList;
use TYPO3\CMS\Backend\Routing\Exception\RouteNotFoundException;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Backend\Service\PageLanguageInformationService;
use TYPO3\CMS\Backend\Template\Components\Buttons\LanguageSelectorBuilder;
use TYPO3\CMS\Backend\Template\Components\ComponentFactory;
use TYPO3\CMS\Backend\Template\ModuleTemplateFactory;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Backend\View\RecordIdentityRenderer;
use TYPO3\CMS\Backend\View\RecordSearchBoxComponent;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\Database\Query\Restriction\WorkspaceRestriction;
use TYPO3\CMS\Core\Imaging\IconFactory;
use TYPO3\CMS\Core\Imaging\IconSize;
use TYPO3\CMS\Core\Messaging\FlashMessageService;
use TYPO3\CMS\Core\Page\PageRenderer;
use TYPO3\CMS\Core\Pagination\SlidingWindowPagination;
use TYPO3\CMS\Core\Schema\LanguageMarker;
use TYPO3\CMS\Core\Schema\TcaSchemaFactory;
use TYPO3\CMS\Core\Type\ContextualFeedbackSeverity;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Core\View\ViewFactoryData;
use TYPO3\CMS\Core\View\ViewFactoryInterface;
use Webconsulting\RecordsListTypes\Event\ModifyRecordViewVariablesEvent;
use Webconsulting\RecordsListTypes\Integration\RecordlistFilter\RecordlistFilterState;
use Webconsulting\RecordsListTypes\Pagination\DatabasePaginator;
use Webconsulting\RecordsListTypes\RecordList\AlternativeDatabaseRecordList;
use Webconsulting\RecordsListTypes\Service\GridConfigurationService;
use Webconsulting\RecordsListTypes\Service\ListSortingViewFactory;
use Webconsulting\RecordsListTypes\Service\PageAccessResolver;
use Webconsulting\RecordsListTypes\Service\RecordDisplayColumnResolver;
use Webconsulting\RecordsListTypes\Service\RecordFieldPermissionService;
use Webconsulting\RecordsListTypes\Service\RecordFilterProviderResolver;
use Webconsulting\RecordsListTypes\Service\RecordFilterQueryService;
use Webconsulting\RecordsListTypes\Service\RecordFilterViewDataFactory;
use Webconsulting\RecordsListTypes\Service\RecordGridDataProvider;
use Webconsulting\RecordsListTypes\Service\RecordListRequestParameterService;
use Webconsulting\RecordsListTypes\Service\RecordSortingService;
use Webconsulting\RecordsListTypes\Service\RecordTranslationGroupingService;
use Webconsulting\RecordsListTypes\Service\RecordViewEnrichmentContext;
use Webconsulting\RecordsListTypes\Service\RecordViewEnrichmentService;
use Webconsulting\RecordsListTypes\Service\TcaTableConfigurationService;
use Webconsulting\RecordsListTypes\Service\ViewModeResolver;
use Webconsulting\RecordsListTypes\Service\ViewTypeRegistry;
use Webconsulting\RecordsListTypes\Utility\ArrayUtility;

/**
 * Extended RecordListController with multiple view mode support.
 *
 * This controller extends the core RecordListController to add
 * alternative view modes (grid, compact, teaser, and custom types)
 * alongside the standard list view.
 *
 * Each view mode has its own rendering method, Fluid template, and CSS.
 * Custom view types can be registered via TSconfig or PSR-14 events.
 *
 * IMPORTANT: We replicate the parent's mainAction() initialization flow
 * to ensure all DocHeader buttons, clipboard, page context etc. work correctly.
 */
final class RecordListController extends CoreRecordListController
{
    /** Whether the clipboard is enabled for this request. */
    private bool $clipboardEnabled = false;

    /**
     * Active request captured during mainAction() so that
     * parent-overridden hooks (renderPageTranslations) can access it.
     */
    private ?ServerRequestInterface $currentRequest = null;

    /** Active non-list view mode used when building return URLs for actions. */
    private string $currentViewMode = 'list';

    /**
     * Languages of records on the listed page that cannot be selected because
     * the page has no translation into them or the site does not configure
     * them. Core lists these records anyway (TYPO3 14.3.11); every
     * DatabaseRecordList this controller creates receives the same ids.
     *
     * @var int[]
     */
    private array $orphanedLanguageIds = [];

    /**
     * The XCLASS is resolved through the DI container (it is registered as a
     * public service), so constructor injection works for additional
     * dependencies as long as the parent dependencies are passed through.
     */
    public function __construct(
        ComponentFactory $componentFactory,
        IconFactory $iconFactory,
        PageRenderer $pageRenderer,
        EventDispatcherInterface $eventDispatcher,
        UriBuilder $uriBuilder,
        ModuleTemplateFactory $moduleTemplateFactory,
        TcaSchemaFactory $tcaSchemaFactory,
        FlashMessageService $flashMessageService,
        PageContextFactory $pageContextFactory,
        LanguageSelectorBuilder $languageSelectorBuilder,
        RecordIdentityRenderer $recordIdentityRenderer,
        PageLanguageInformationService $pageLanguageInformationService,
        private readonly ViewModeResolver $viewModeResolver,
        private readonly ViewTypeRegistry $viewTypeRegistry,
        private readonly GridConfigurationService $gridConfigurationService,
        private readonly RecordGridDataProvider $recordGridDataProvider,
        private readonly RecordFilterQueryService $recordFilterQueryService,
        private readonly RecordFilterViewDataFactory $recordFilterViewDataFactory,
        private readonly RecordSortingService $recordSortingService,
        private readonly RecordListRequestParameterService $requestParameterService,
        private readonly ListSortingViewFactory $listSortingViewFactory,
        private readonly TcaTableConfigurationService $tcaConfigurationService,
        private readonly RecordDisplayColumnResolver $displayColumnResolver,
        private readonly RecordViewEnrichmentService $viewEnrichmentService,
        private readonly RecordTranslationGroupingService $translationGroupingService,
        private readonly ViewFactoryInterface $viewFactory,
        private readonly ConnectionPool $connectionPool,
        private readonly Context $context,
        private readonly RecordFilterProviderResolver $filterProviderResolver,
        private readonly RecordlistFilterState $recordlistFilterState,
        private readonly RecordFieldPermissionService $fieldPermissionService,
        private readonly PageAccessResolver $pageAccessResolver,
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct(
            $componentFactory,
            $iconFactory,
            $pageRenderer,
            $eventDispatcher,
            $uriBuilder,
            $moduleTemplateFactory,
            $tcaSchemaFactory,
            $flashMessageService,
            $pageContextFactory,
            $languageSelectorBuilder,
            $recordIdentityRenderer,
            $pageLanguageInformationService,
        );
    }

    private function createViewEnrichmentContext(bool $isPageTranslationsList = false): RecordViewEnrichmentContext
    {
        return new RecordViewEnrichmentContext(
            $this->pageContext,
            $this->currentViewMode,
            $this->currentRequest,
            $this->orphanedLanguageIds,
            $isPageTranslationsList,
        );
    }

    /**
     * @return array<array<string>>
     */
    private function getTableTsConfigOverTca(): array
    {
        $tableConfig = $this->modTSconfig['table'] ?? [];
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

    /**
     * Main action - renders the appropriate view based on displayMode.
     *
     * Supported modes:
     * - list: Standard table view (parent controller)
     * - grid: Card-based grid view with thumbnails, drag-and-drop, and language flags
     * - compact: Dense single-line table view with fixed columns
     * - teaser: News-style card view with title, date, and description
     * - Custom types registered via TSconfig or PSR-14 RegisterViewModesEvent
     *
     * We replicate the parent's initialization to ensure buttons and context are set up.
     */
    #[\Override]
    public function mainAction(ServerRequestInterface $request): ResponseInterface
    {
        $this->currentRequest = $request;
        // Get view mode resolver

        $requestParams = ArrayUtility::mergedRequestParameters($request);
        $pageContextAttr = $request->getAttribute('pageContext');
        $rawPageId = $pageContextAttr instanceof PageContext
            ? $pageContextAttr->pageId
            : ArrayUtility::intValue($requestParams['id'] ?? null);
        $resolvedForMode = $pageContextAttr instanceof PageContext
            ? $this->pageAccessResolver->resolveAccessibleLivePageIdFromPageContext($pageContextAttr)
            : $this->pageAccessResolver->resolveAccessibleLivePageId($rawPageId);
        if ($resolvedForMode === null
            && $pageContextAttr instanceof PageContext
            && $pageContextAttr->pageId > 0
            && $pageContextAttr->isAccessible()
        ) {
            // Core lets the user open this page, but it is none this extension's
            // views can show, for example a page deleted in the current workspace.
            // The List view is core's; it knows what to show here.
            $this->currentViewMode = 'list';

            return parent::mainAction($request);
        }
        $pageId = $resolvedForMode ?? 0;
        $requestedTable = ArrayUtility::stringValue($requestParams['table'] ?? null);

        // Get the active view mode
        $viewMode = $this->viewModeResolver->getActiveViewMode($request, $pageId, $requestedTable);
        if ($viewMode === 'list' || !$this->viewModeResolver->isModeAllowed($viewMode, $pageId)) {
            $this->currentViewMode = 'list';
            // Delegate to parent for standard List View
            return parent::mainAction($request);
        }
        $this->currentViewMode = $viewMode;

        // =========================================================================
        // Grid View rendering - replicate parent initialization for DocHeader buttons
        // =========================================================================

        // Initialize from parent's flow - type-narrow attributes for PHPStan
        $moduleDataAttr = $request->getAttribute('moduleData');
        if (!$pageContextAttr instanceof PageContext
            || !$moduleDataAttr instanceof ModuleData) {
            return parent::mainAction($request);
        }
        $this->pageContext = $pageContextAttr;
        $moduleData = $moduleDataAttr;
        $this->moduleData = $moduleData;

        $languageService = $this->getLanguageService();
        $backendUser = $this->getBackendUserAuthentication();

        $resolvedPageId = $this->pageAccessResolver->resolveAccessibleLivePageIdFromPageContext($this->pageContext, $backendUser);

        $this->pageRenderer->addInlineLanguageLabelFile('EXT:core/Resources/Private/Language/locallang_mod_web_list.xlf');
        // Labels used by GridViewActions.js and CanvasView.js; every prefix must exist in locallang.xlf
        foreach (['drag.', 'action.', 'notification.', 'a11y.', 'pagination.', 'state.', 'workspace.', 'canvas.'] as $labelPrefix) {
            $this->pageRenderer->addInlineLanguageLabelFile('EXT:records_list_types/Resources/Private/Language/locallang.xlf', $labelPrefix);
        }
        $this->pageRenderer->addInlineLanguageLabelFile('EXT:core/Resources/Private/Language/locallang_core.xlf', 'labels.no_title');
        $this->pageRenderer->loadJavaScriptModule('@typo3/backend/element/dispatch-modal-button.js');
        $this->pageRenderer->loadJavaScriptModule('@typo3/backend/element/contextual-record-edit-trigger.js');

        BackendUtility::lockRecords();
        $pointer = max(0, ArrayUtility::intValue($requestParams['pointer'] ?? null));
        $this->table = ArrayUtility::stringValue($requestParams['table'] ?? null);
        $this->searchTerm = trim(ArrayUtility::stringValue($requestParams['searchTerm'] ?? null));
        $this->returnUrl = GeneralUtility::sanitizeLocalUrl(
            ArrayUtility::stringValue($requestParams['returnUrl'] ?? null),
            $request,
        );
        $cmd = ArrayUtility::stringValue($requestParams['cmd'] ?? null);

        // Ensure default language is included, and normalize own-workspace version
        // page contexts onto their canonical live page id so record listing,
        // permissions, TSconfig and saved layouts operate on one consistent id.
        $languagesToDisplay = $this->pageContext->selectedLanguageIds;
        $needsDefaultLanguage = !in_array(LanguageMarker::DEFAULT_LANGUAGE, $languagesToDisplay, true);
        if ($needsDefaultLanguage) {
            $languagesToDisplay = array_merge([LanguageMarker::DEFAULT_LANGUAGE], $languagesToDisplay);
        }
        $targetContextPageId = $resolvedPageId ?? $this->pageContext->pageId;
        if ($needsDefaultLanguage || $targetContextPageId !== $this->pageContext->pageId) {
            $this->pageContext = $this->pageContextFactory->createWithLanguages(
                $request,
                $targetContextPageId,
                $languagesToDisplay,
                $backendUser,
            );
            $request = $request->withAttribute('pageContext', $this->pageContext);
            $this->currentRequest = $request;
        }
        $moduleData->set('languages', $languagesToDisplay);

        $siteLanguages = $this->pageContext->site->getAvailableLanguages($backendUser, false, $this->pageContext->pageId);
        $backendUser->pushModuleData($moduleData->getModuleIdentifier(), $moduleData->toArray());

        // Load module configuration
        $this->modTSconfig = $this->pageContext->getModuleTsConfig('web_list');

        // Clipboard settings
        if (($this->modTSconfig['enableClipBoard'] ?? '') === 'activated') {
            $moduleData->set('clipBoard', true);
            $this->allowClipboard = false;
        } elseif (($this->modTSconfig['enableClipBoard'] ?? '') === 'selectable') {
            $this->allowClipboard = true;
        } elseif (($this->modTSconfig['enableClipBoard'] ?? '') === 'deactivated') {
            $moduleData->set('clipBoard', false);
            $this->allowClipboard = false;
        }

        // Search settings
        $this->allowSearch = !(bool)($this->modTSconfig['disableSearchBox'] ?? false);
        if ($this->searchTerm !== '') {
            $this->allowSearch = true;
            $moduleData->set('searchBox', true);
        }
        $searchLevelConfig = $this->modTSconfig['searchLevel'] ?? null;
        $searchLevelDefault = 0;
        if (is_array($searchLevelConfig)) {
            $rawDefault = $searchLevelConfig['default'] ?? 0;
            $searchLevelDefault = is_numeric($rawDefault) ? (int)$rawDefault : 0;
        }
        $searchLevels = ArrayUtility::intValue($requestParams['search_levels'] ?? null, $searchLevelDefault);

        $this->orphanedLanguageIds = $this->pageLanguageInformationService->getOrphanedLanguageIds(
            $this->pageContext->languageInformation,
            $backendUser,
        );
        $dbList = $this->createDatabaseRecordList($request);

        // Initialize clipboard
        $clipboard = $this->initializeClipboard($request, (bool)$moduleData->get('clipBoard'));
        $dbList->clipObj = $clipboard;

        // Store clipboard state for renderViewContent()
        $this->clipboardEnabled = (bool)$moduleData->get('clipBoard');

        // Create module template (this sets up the backend frame)
        $view = $this->moduleTemplateFactory->create($request);

        $additionalContentTop = '';
        $additionalContentBottom = '';
        if ($resolvedPageId !== null) {
            $additionalRecordListEvent = new RenderAdditionalContentToRecordListEvent($request);
            $this->eventDispatcher->dispatch($additionalRecordListEvent);
            $additionalContentTop = $additionalRecordListEvent->getAdditionalContentAbove();
            $additionalContentBottom = $additionalRecordListEvent->getAdditionalContentBelow();
        }

        $customContent = '';
        if ($resolvedPageId !== null
            || ($this->pageContext->pageId === 0 && $searchLevels !== 0 && $this->searchTerm !== '')) {
            $effectivePageId = $resolvedPageId ?? 0;
            if ($cmd === 'delete' && $request->getMethod() === 'POST') {
                $this->deleteRecords($request, $clipboard);
            }
            $dbList->start($effectivePageId, $this->table, $pointer, $this->searchTerm, $searchLevels);
            $customContent = $this->renderViewContent($request, $dbList, $effectivePageId, $this->table, $this->searchTerm, $searchLevels, $viewMode);
        }

        // Page title
        if ($this->pageContext->pageId === 0) {
            $typo3ConfVars = is_array($GLOBALS['TYPO3_CONF_VARS'] ?? null) ? $GLOBALS['TYPO3_CONF_VARS'] : [];
            $sysConfig = is_array($typo3ConfVars['SYS'] ?? null) ? $typo3ConfVars['SYS'] : [];
            $sitenameVal = $sysConfig['sitename'] ?? '';
            $title = is_string($sitenameVal) ? $sitenameVal : '';
        } elseif ($resolvedPageId !== null) {
            $title = $this->pageContext->getPageTitle();
        } else {
            $title = '';
        }

        // Page translations
        $pageTranslationsHtml = '';
        if ($resolvedPageId !== null && $resolvedPageId !== 0 && $this->searchTerm === '' && $cmd === '' && $this->table === '' && $this->showPageTranslations()) {
            $pageTranslationsHtml = $this->renderPageTranslations($dbList, $siteLanguages);
        }

        // Search box - use full searchLevels (grid/compact now support search properly)
        $searchBoxHtml = '';
        if ($this->allowSearch && (bool)$moduleData->get('searchBox')) {
            $searchBoxHtml = $this->renderSearchBox($request, $dbList, $this->searchTerm, $searchLevels);
        }

        // Clipboard
        $clipboardHtml = '';
        if ((bool)$moduleData->get('clipBoard') && ($customContent !== '' || $clipboard->hasElements())) {
            $clipboardHtml = '<hr class="spacer"><typo3-backend-clipboard-panel return-url="' . htmlspecialchars((string)$dbList->listURL()) . '"></typo3-backend-clipboard-panel>';
        }

        // Set page title
        $view->setTitle(
            (string)($languageService->translate('title', 'backend.modules.list') ?? ''),
            $title,
        );

        // Add page breadcrumb
        if ($resolvedPageId !== null && $this->pageContext->pageRecord !== null) {
            $view->getDocHeaderComponent()->setPageBreadcrumb($this->pageContext->pageRecord);
        }

        // Same warning as the core list view for records in orphaned languages
        if ($this->orphanedLanguageIds !== []) {
            $view->addFlashMessage(
                $this->pageLanguageInformationService->getOrphanedLanguageMessage(
                    $this->pageContext->languageInformation,
                    $this->orphanedLanguageIds,
                    $languageService,
                ) . ' ' . $languageService->sL('core.mod_web_list:orphanedLanguageWarning.marked'),
                $languageService->sL('backend.layout:orphanedLanguageWarningTitle'),
                ContextualFeedbackSeverity::WARNING,
            );
        }

        // =========================================================================
        // DocHeader buttons - using parent's method for proper button bar setup
        // =========================================================================
        $this->getDocHeaderButtons($view, $clipboard, $request, $dbList);

        // Assign all view variables
        $view->assignMultiple([
            'pageId' => $resolvedPageId ?? 0,
            'pageTitle' => $title,
            'isPageEditable' => $resolvedPageId !== null && $this->isPageEditable(),
            'additionalContentTop' => $additionalContentTop,
            'pageTranslationsHtml' => $pageTranslationsHtml,
            'searchBoxHtml' => $searchBoxHtml,
            'tableListHtml' => $customContent, // Custom view content instead of table
            'clipboardHtml' => $clipboardHtml,
            'additionalContentBottom' => $additionalContentBottom,
        ]);

        return $view->renderResponse('RecordList');
    }

    /**
     * Override renderSearchBox to use the 'records' route with displayMode parameter.
     * This ensures the view mode is preserved when submitting a search and that
     * the search actually goes to the grid view controller, not the core list view.
     */
    #[\Override]
    protected function renderSearchBox(
        ServerRequestInterface $request,
        DatabaseRecordList $dbList,
        string $searchWord,
        int $searchLevels,
    ): string {
        // Get the current view mode
        $viewMode = $this->viewModeResolver->getActiveViewMode($request, $this->pageContext->pageId, $this->table);

        // Build the search URL using the 'records' route (not web_list)
        // This is critical - dbList->listURL() returns a web_list URL which bypasses our controller

        $searchParams = [
            'id' => $this->pageContext->pageId,
            'displayMode' => $viewMode,
        ];

        $requestParams = ArrayUtility::mergedRequestParameters($request);

        // Preserve table filter if set
        if ($this->table !== '') {
            $searchParams['table'] = $this->table;
        }
        foreach (['filters', 'recordFilters', 'sort', 'sortingMode'] as $param) {
            if (isset($requestParams[$param]) && $requestParams[$param] !== '') {
                $searchParams[$param] = $requestParams[$param];
            }
        }

        try {
            $baseUrl = (string)$this->uriBuilder->buildUriFromRoute('records', $searchParams);
        } catch (RouteNotFoundException) {
            // Fallback to dbList URL if route building fails
            $baseUrl = (string)$dbList->listURL('', '-1', 'pointer,searchTerm,displayMode');
            $separator = str_contains($baseUrl, '?') ? '&' : '?';
            $baseUrl .= $separator . 'displayMode=' . urlencode($viewMode);
        }

        $searchLevelItems = [];
        $searchLevelCfg = $this->modTSconfig['searchLevel'] ?? null;
        if (is_array($searchLevelCfg) && is_array($searchLevelCfg['items'] ?? null)) {
            $searchLevelItems = $searchLevelCfg['items'];
        }

        return GeneralUtility::makeInstance(RecordSearchBoxComponent::class)
            ->setAllowedSearchLevels($searchLevelItems)
            ->setSearchWord($searchWord)
            ->setSearchLevel($searchLevels)
            ->render($request, $baseUrl);
    }

    /**
     * Preserve active view mode, filter, search and sorting state on docheader
     * toggles ("Show search", "Show clipboard") in every view.
     *
     * Core's createModuleUri() casts every parameter value to string and would
     * fail on nested parameters such as recordFilters[table][id], so we build
     * the URI directly without delegating to the parent.
     *
     * @param array<mixed, mixed> $params
     */
    #[\Override]
    protected function createModuleUri(ServerRequestInterface $request, array $params = []): string
    {
        $requestParams = ArrayUtility::mergedRequestParameters($request);
        $baseParams = array_replace(
            $this->requestParameterService->getPreservedListParameters($request),
            [
                'id' => $this->pageContext->pageId,
                'table' => $this->table,
                'searchTerm' => $this->searchTerm,
            ],
        );
        if ($this->currentViewMode !== '') {
            $baseParams['displayMode'] = $this->currentViewMode;
        }
        foreach (['sortField', 'sortRev'] as $classicSortParam) {
            if (isset($requestParams[$classicSortParam]) && is_scalar($requestParams[$classicSortParam]) && (string)$requestParams[$classicSortParam] !== '') {
                $baseParams[$classicSortParam] = $requestParams[$classicSortParam];
            }
        }

        $merged = array_replace($baseParams, $params);
        $merged = array_filter($merged, static function (mixed $value): bool {
            if ($value === null) {
                return false;
            }
            if (is_array($value)) {
                return $value !== [];
            }

            return is_scalar($value) && trim((string)$value) !== '';
        });

        return (string)$this->uriBuilder->buildUriFromRequest($request, $merged);
    }

    /**
     * Preserve active view mode, filter and sorting state when switching
     * languages via the docheader language selector (resetting pointer like core).
     *
     * @param array<mixed, mixed> $additionalParams
     */
    #[\Override]
    protected function buildListUrl(ServerRequestInterface $request, array $additionalParams = []): string
    {
        $requestParams = ArrayUtility::mergedRequestParameters($request);
        $urlParams = array_replace(
            ['id' => $this->pageContext->pageId],
            $this->requestParameterService->getPreservedListParameters($request),
        );
        unset($urlParams['pointer']);

        if ($this->currentViewMode !== '') {
            $urlParams['displayMode'] = $this->currentViewMode;
        }
        if ($this->table !== '') {
            $urlParams['table'] = $this->table;
        } else {
            unset($urlParams['table']);
        }
        if ($this->searchTerm !== '') {
            $urlParams['searchTerm'] = $this->searchTerm;
        } else {
            unset($urlParams['searchTerm']);
        }
        $sortField = ArrayUtility::stringValue($requestParams['sortField'] ?? null);
        if ($sortField !== '') {
            $urlParams['sortField'] = $sortField;
        }
        if (array_key_exists('sortRev', $requestParams) && is_scalar($requestParams['sortRev']) && (string)$requestParams['sortRev'] !== '') {
            $urlParams['sortRev'] = $requestParams['sortRev'];
        }

        $urlParams = array_replace($urlParams, $additionalParams);

        return (string)$this->uriBuilder->buildUriFromRoute('records', $urlParams);
    }

    /**
     * Render any view type (grid, compact, teaser, or custom).
     *
     * All view types share the same data pipeline: fetch records, enrich with
     * display values, build pagination, create action buttons, and render via
     * Fluid. The only differences are handled by ViewTypeRegistry (template,
     * CSS, JS, display columns) and by computing all optional data (sorting
     * toggle, column headers, language flags) for every
     * view -- templates simply ignore what they don't need.
     */
    private function renderViewContent(
        ServerRequestInterface $request,
        AlternativeDatabaseRecordList $dbList,
        int $pageId,
        string $table,
        string $searchTerm,
        int $searchLevels,
        string $viewMode,
    ): string {
        // Get view type configuration (null = unknown type, fall back to grid)
        $viewConfig = $this->viewTypeRegistry->getViewType($viewMode, $pageId);
        if ($viewConfig === null) {
            $viewMode = 'grid';
            $viewConfig = $this->viewTypeRegistry->getViewType($viewMode, $pageId);
        }

        // Services

        // Parse request parameters once at the action boundary.
        $requestParams = ArrayUtility::mergedRequestParameters($request);
        $sortParams = (array)($requestParams['sort'] ?? []);
        $sortingModeParams = (array)($requestParams['sortingMode'] ?? []);

        // Display columns configuration from ViewTypeRegistry
        $columnsConfig = $this->viewTypeRegistry->getDisplayColumnsConfig($viewMode, $pageId);

        // Get tables to display
        $tablesToRender = $this->getSearchableTables($pageId, $table, $searchTerm, $searchLevels, $request);

        // Collect all records grouped by table
        $tableData = [];
        $hasAnyActiveFilters = false;
        foreach ($tablesToRender as $tableName) {
            $tableConfig = $this->gridConfigurationService->getTableConfig($tableName, $pageId);
            $filterViewData = $this->recordFilterViewDataFactory->createForTable($tableName, $pageId, $viewMode, $request);
            if (is_string($filterViewData['activeFiltersJson'] ?? null) && $filterViewData['activeFiltersJson'] !== '') {
                $hasAnyActiveFilters = true;
            }

            // TCA info for sorting capabilities
            $tcaForTable = $this->tcaConfigurationService->getTcaForTable($tableName);
            $tcaCtrl = $tcaForTable['ctrl'];
            $sortbyVal = $tcaCtrl['sortby'] ?? '';
            $sortbyFieldName = is_string($sortbyVal) ? $sortbyVal : '';
            $hasSortbyField = $sortbyFieldName !== '';

            // Per-table sorting mode (manual drag vs. field-based)
            $sortingModeVal = $sortingModeParams[$tableName] ?? '';
            $sortingMode = is_string($sortingModeVal) ? $sortingModeVal : '';
            if ($sortingMode === '') {
                $sortingMode = $hasSortbyField ? 'manual' : 'field';
            }

            // Per-table sorting parameters
            $tableSortParams = is_array($sortParams[$tableName] ?? null) ? $sortParams[$tableName] : [];
            $sortFieldVal = $tableSortParams['field'] ?? '';
            $sortField = is_string($sortFieldVal) ? $sortFieldVal : '';
            $sortDirVal = $tableSortParams['direction'] ?? 'asc';
            $sortDirection = is_string($sortDirVal) ? $sortDirVal : 'asc';
            $sortDirection = strtolower($sortDirection) === 'desc' ? 'desc' : 'asc';

            // In manual mode, sort by the TCA sortby field; otherwise ensure the
            // requested sort field is readable and not a password/internal column.
            if ($sortingMode === 'manual' && $hasSortbyField) {
                $sortField = $sortbyFieldName;
            } elseif ($sortField !== '' && !$this->isUserAllowedToSortByField($tableName, $sortField, $tcaCtrl)) {
                $sortField = '';
            }

            $isSingleTableMode = ($table !== '');
            $isSearching = ($searchTerm !== '');
            $hasActiveFilters = $this->recordFilterQueryService->hasActiveConfiguredFilters($tableName, $pageId, $request);

            // Single-table mode paginates fully; multi-table mode shows a
            // limited per-table preview with an "Expand table" link instead.
            $recordCount = $isSearching
                ? $this->getRecordCountUsingDbList($tableName, $pageId, $searchTerm, $searchLevels, $request)
                : $this->getRecordCountUsingDbList($tableName, $pageId, '', 0, $request);
            if ($isSingleTableMode) {
                $itemsPerPage = $this->getItemsPerPage($viewMode, $pageId);
                $currentPointer = $this->requestParameterService->getCurrentPointer($request, $tableName);
                if ($itemsPerPage > 0) {
                    $maxPage = max(1, (int)ceil($recordCount / $itemsPerPage));
                    $currentPointer = min($currentPointer, $maxPage);
                }
            } else {
                $itemsPerPage = $this->getItemsLimitPerTable($viewMode, $pageId);
                $currentPointer = 1;
            }
            $offset = ($currentPointer - 1) * $itemsPerPage;
            $records = $this->getRecordsUsingDbList(
                $request,
                $tableName,
                $pageId,
                ($isSearching || $isSingleTableMode) ? $searchTerm : '',
                ($isSearching || $isSingleTableMode) ? $searchLevels : 0,
                $itemsPerPage,
                $offset,
                $sortField,
                $sortDirection,
            );
            $hasMore = !$isSingleTableMode && $recordCount > count($records);

            if ($records === [] && !$isSingleTableMode) {
                continue;
            }

            // Action buttons
            $actionButtons = $dbList->getTableActions(
                $tableName,
                $recordCount,
                $isSingleTableMode,
            );

            // Table URLs
            $singleTableUrl = '';
            $clearTableUrl = '';
            try {
                $singleTableUrlParams = [
                    'id' => $pageId,
                    'table' => $tableName,
                    'displayMode' => $viewMode,
                ];
                $singleTableUrlParams = array_replace($singleTableUrlParams, $this->requestParameterService->getPreservedListParameters($request));
                $singleTableUrl = (string)$this->uriBuilder->buildUriFromRoute('records', $singleTableUrlParams);
                $clearTableUrlParams = [
                    'id' => $pageId,
                    'displayMode' => $viewMode,
                ];
                $clearTableUrlParams = array_replace($clearTableUrlParams, $this->requestParameterService->getPreservedListParameters($request));
                unset($clearTableUrlParams['table']);
                $clearTableUrl = (string)$this->uriBuilder->buildUriFromRoute('records', $clearTableUrlParams);
            } catch (RouteNotFoundException) {
            }

            // Display columns (from ViewTypeRegistry config)
            $columnsArray = is_array($columnsConfig['columns'] ?? null) ? $columnsConfig['columns'] : [];
            $columnResolver = $this->displayColumnResolver;
            if ((bool)($columnsConfig['fromTCA'] ?? false)) {
                $displayColumns = $columnResolver->getDisplayColumns($tableName, ArrayUtility::stringKeyArray($this->modTSconfig));
            } elseif ($columnsArray !== []) {
                $displayColumns = $columnResolver->getSpecificDisplayColumns($tableName, $columnsArray, $tableConfig['descriptionField']);
            } else {
                $displayColumns = $columnResolver->getTeaserDisplayColumns($tableName, $tableConfig['descriptionField']);
            }

            $enrichmentContext = $this->createViewEnrichmentContext();
            $enrichedRecords = $this->viewEnrichmentService->enrichForAlternativeViews(
                $records,
                $displayColumns,
                $tableName,
                $enrichmentContext,
            );

            // Separate connected translations from default-language / free-mode records
            $enrichedRecords = $this->translationGroupingService->groupTranslationsOnRecords(
                $enrichedRecords,
                $tableName,
                $pageId,
                $this->recordGridDataProvider,
                $enrichmentContext,
            );

            // Assign a per-GROUP zebra class here so every row a template
            // renders (parent + all its translation slots) ends up with the
            // same `groupClass`. Doing it in PHP removes Fluid's inline
            // expression / boolean edge cases that were silently dropping
            // the class client-side.
            $groupIndex = 0;
            foreach ($enrichedRecords as &$recordRef) {
                $groupIndex++;
                $groupClass = ($groupIndex % 2 === 0)
                    ? 'compactview-row--group-even'
                    : 'compactview-row--group-odd';
                $recordRef['groupClass'] = $groupClass;
                if (is_array($recordRef['translations'] ?? null)) {
                    /** @var array<int, array<string, mixed>> $translations */
                    $translations = $recordRef['translations'];
                    foreach ($translations as &$translationRef) {
                        $translationRef['groupClass'] = $groupClass;
                    }
                    unset($translationRef);
                    $recordRef['translations'] = $translations;
                }
            }
            unset($recordRef);

            // Strip unreadable exclude fields and passwords from rawRecord once
            // all permission, action, and visibility flags have been computed,
            // before pagination, event listeners, or templates can reach them.
            $enrichedRecords = $this->fieldPermissionService->sanitizeRecordsForView($tableName, $enrichedRecords);

            // Pagination (built from sanitized records so paginator->getPaginatedItems()
            // never exposes unsanitized rows to custom views or event listeners).
            $paginationData = $this->buildPagination(
                $enrichedRecords,
                $recordCount,
                $currentPointer,
                $itemsPerPage,
                $tableName,
                $pageId,
                $viewMode,
                $request,
            );

            // Sorting dropdown / toggle data
            $sortableFields = $this->recordGridDataProvider->getSortableFields($tableName);
            $sortingDropdown = $this->listSortingViewFactory->buildSortingDropdown(
                $tableName,
                $sortableFields,
                $sortField,
                $sortDirection,
                $pageId,
                $viewMode,
                $request,
            );

            // Sorting mode toggle (used by GridView template for manual/field switch)
            $sortingModeToggle = null;
            if ($hasSortbyField) {
                $sortingModeToggle = $this->listSortingViewFactory->buildSortingModeToggle(
                    $tableName,
                    $sortingMode,
                    $sortDirection,
                    $pageId,
                    $viewMode,
                    $request,
                );
            }

            // Sortable column headers (used by CompactView template). In
            // single-table mode we also enable native "Edit this column"
            // multi-edit entries inside each header dropdown.
            $sortableColumnHeaders = $this->listSortingViewFactory->getSortableColumnHeaders(
                $tableName,
                $displayColumns,
                $sortField,
                $sortDirection,
                $pageId,
                $viewMode,
                $request,
                $isSingleTableMode,
            );
            $bulkEditHeader = $this->listSortingViewFactory->buildBulkEditHeader(
                $tableName,
                $displayColumns,
                $pageId,
                $viewMode,
                $request,
                $isSingleTableMode,
            );

            // Last record UID for drag-drop end dropzone (used by GridView template)
            $lastRecordUid = '';
            if ($enrichedRecords !== []) {
                $lastUidVal = $enrichedRecords[array_key_last($enrichedRecords)]['uid'] ?? 0;
                $lastRecordUid = is_scalar($lastUidVal) ? (string)$lastUidVal : '';
            }

            // Drag-and-drop reordering
            $canReorder = $sortingMode === 'manual' && $hasSortbyField;

            // Multi Record Selection action buttons (Edit, Delete, Transfer/Remove clipboard)
            $displayColumnFields = array_map(static fn(array $col): string => $col['field'], $displayColumns);
            $displayColumnFields = array_values(array_filter($displayColumnFields, static fn(string $f): bool => $f !== ''));
            $recordUids = array_map(
                static fn(array $record): int => is_numeric($record['uid'] ?? null) ? (int)$record['uid'] : 0,
                $enrichedRecords,
            );
            $recordUids = array_values(array_filter($recordUids, static fn(int $uid): bool => $uid > 0));
            $multiRecordSelectionActionsHtml = $this->renderMultiRecordSelectionActions(
                $tableName,
                $pageId,
                $viewMode,
                $request,
                $dbList->clipObj,
                $recordUids,
                $displayColumnFields,
            );

            $tableData[] = [
                'tableName' => $tableName,
                'tableIdentifier' => $tableName,
                'tableHeading' => $this->buildTableHeading($tableName, $recordCount, $isSingleTableMode, $singleTableUrl, $clearTableUrl, $dbList->disableSingleTableView),
                'tableLabel' => $this->getTableLabel($tableName),
                'tableIcon' => $this->getTableIcon($tableName),
                'tableConfig' => $tableConfig,
                'filters' => $filterViewData,
                'records' => $enrichedRecords,
                'hasThumbnails' => $this->recordGridDataProvider->recordsContainThumbnails($enrichedRecords),
                'recordCount' => $recordCount,
                'hasMore' => $hasMore,
                'hasActiveFilters' => $hasActiveFilters,
                'emptyState' => $this->buildEmptyState(
                    $hasActiveFilters,
                    $searchTerm,
                    $filterViewData,
                    $this->hasSavedExternalFilter($tableName, $pageId),
                ),
                'multiSelectEnabled' => true,
                'lastRecordUid' => $lastRecordUid,
                'actionButtons' => $actionButtons,
                'sortingDropdown' => $sortingDropdown,
                'sortingModeToggle' => $sortingModeToggle,
                'sortableColumnHeaders' => $sortableColumnHeaders,
                'bulkEditHeader' => $bulkEditHeader,
                'singleTableUrl' => $singleTableUrl,
                'clearTableUrl' => $clearTableUrl,
                'formActionUrl' => $singleTableUrl,
                'displayColumns' => $displayColumns,
                'isFiltered' => $isSingleTableMode && $table === $tableName,
                'canReorder' => $canReorder,
                'sortField' => $sortField,
                'sortDirection' => $sortDirection,
                'hasSortbyField' => $hasSortbyField,
                'sortingMode' => $sortingMode,
                'sortbyFieldName' => $sortbyFieldName,
                'paginator' => $paginationData['paginator'],
                'pagination' => $paginationData['pagination'],
                'paginationUrl' => $paginationData['currentUrl'],
                'multiRecordSelectionActionsHtml' => $multiRecordSelectionActionsHtml,
            ];
        }

        // Load CSS and JS from ViewTypeRegistry
        foreach ($this->viewTypeRegistry->getCssFiles($viewMode, $pageId) as $cssFile) {
            $this->pageRenderer->addCssFile($cssFile);
        }
        foreach ($this->viewTypeRegistry->getJsModules($viewMode, $pageId) as $jsModule) {
            $this->pageRenderer->loadJavaScriptModule($jsModule);
        }
        if ($hasAnyActiveFilters) {
            $this->pageRenderer->loadJavaScriptModule('@webconsulting/records-list-types/RecordFilters.js');
        }
        $this->pageRenderer->loadJavaScriptModule('@typo3/backend/column-selector-button.js');

        // Multi Record Selection JS modules (TYPO3 core API for bulk actions)
        $this->pageRenderer->loadJavaScriptModule('@typo3/backend/multi-record-selection.js');
        $this->pageRenderer->loadJavaScriptModule('@typo3/backend/multi-record-selection-delete-action.js');
        $this->pageRenderer->loadJavaScriptModule('@typo3/backend/multi-record-selection-edit-action.js');
        // recordlist.js handles copyMarked/removeMarked via form submission
        $this->pageRenderer->loadJavaScriptModule('@typo3/backend/recordlist.js');

        // Create the view from ViewTypeRegistry template paths
        $templatePaths = $this->viewTypeRegistry->getTemplatePaths($viewMode, $pageId);
        $viewFactoryData = new ViewFactoryData(
            templateRootPaths: $templatePaths['templateRootPaths'],
            partialRootPaths: $templatePaths['partialRootPaths'],
            layoutRootPaths: $templatePaths['layoutRootPaths'],
            request: $request,
        );

        $view = $this->viewFactory->create($viewFactoryData);
        $variables = [
            'pageId' => $pageId,
            'tableData' => $tableData,
            'currentTable' => $table,
            'searchTerm' => $searchTerm,
            'viewMode' => $viewMode,
            'viewConfig' => $viewConfig,
            'clipboardEnabled' => $this->clipboardEnabled,
        ];
        $variablesEvent = new ModifyRecordViewVariablesEvent(
            $viewMode,
            $pageId,
            $table,
            $request,
            $variables,
        );
        $this->eventDispatcher->dispatch($variablesEvent);
        $view->assignMultiple($variablesEvent->getVariables());

        return $view->render($templatePaths['template']);
    }

    /**
     * @param array<string, mixed> $tcaCtrl
     */
    private function isUserAllowedToSortByField(string $tableName, string $field, array $tcaCtrl): bool
    {
        if (!$this->fieldPermissionService->canUserReadTable($tableName)) {
            return false;
        }
        if ($field === 'uid') {
            return true;
        }
        $labelField = is_string($tcaCtrl['label'] ?? null) ? $tcaCtrl['label'] : '';
        $sortbyField = is_string($tcaCtrl['sortby'] ?? null) ? $tcaCtrl['sortby'] : '';
        if ($field === $labelField || ($sortbyField !== '' && $field === $sortbyField)) {
            return true;
        }
        if ($this->fieldPermissionService->isPasswordField($tableName, $field)
            || $this->fieldPermissionService->isNonDisplayableFieldType($tableName, $field)
            || $this->fieldPermissionService->isCompositeOrInternalField($tableName, $field)
        ) {
            return false;
        }

        return $this->fieldPermissionService->canUserReadField($tableName, $field);
    }

    /**
     * Get tables that should be rendered, considering search.
     *
     * When searching, checks which tables have matching records.
     * When not searching, returns tables with records on the current page.
     *
     * @param int $pageId The current page ID
     * @param string $specificTable If set, only this table is returned
     * @param string $searchTerm The search term
     * @param int $searchLevels The search depth level
     * @param ServerRequestInterface $request The current request
     * @return array<int, string> List of table names
     */
    private function getSearchableTables(
        int $pageId,
        string $specificTable,
        string $searchTerm,
        int $searchLevels,
        ServerRequestInterface $request,
    ): array {
        if ($specificTable !== '' && !$this->tcaSchemaFactory->has($specificTable)) {
            return [];
        }
        $dbList = $this->createDatabaseRecordListForTable($specificTable, $pageId, $searchTerm, $searchLevels, $request);
        $tables = $dbList->getTablesToRender();
        if ($specificTable !== '') {
            return $tables;
        }

        return array_values(array_filter(
            $tables,
            fn(string $table): bool => $this->getRecordCountUsingDbList($table, $pageId, $searchTerm, $searchLevels, $request) > 0,
        ));
    }

    /**
     * Create a properly initialized DatabaseRecordList for a specific table.
     *
     * This ensures the DatabaseRecordList has the correct internal state for
     * search queries, including searchString, searchLevels, and page context.
     *
     * @param string $tableName The table to initialize for
     * @param int $pageId The current page ID
     * @param string $searchTerm The search term
     * @param int $searchLevels The search depth level
     * @param ServerRequestInterface $request The current request
     * @return AlternativeDatabaseRecordList The initialized record list
     */
    private function createDatabaseRecordListForTable(
        string $tableName,
        int $pageId,
        string $searchTerm,
        int $searchLevels,
        ServerRequestInterface $request,
    ): AlternativeDatabaseRecordList {
        $dbList = $this->createDatabaseRecordList($request);
        $dbList->start($pageId, $tableName, 0, $searchTerm, $searchLevels);
        return $dbList;
    }

    private function createDatabaseRecordList(ServerRequestInterface $request): AlternativeDatabaseRecordList
    {
        $backendUser = $this->getBackendUserAuthentication();
        $dbList = GeneralUtility::makeInstance(AlternativeDatabaseRecordList::class);
        $dbList->setRequest($request);
        if ($this->moduleData instanceof ModuleData) {
            $dbList->setModuleData($this->moduleData);
        }
        $dbList->calcPerms = $this->pageContext->pagePermissions;
        $dbList->returnUrl = $this->returnUrl;
        $dbList->showClipboardActions = true;
        $dbList->disableSingleTableView = (bool)($this->modTSconfig['disableSingleTableView'] ?? false);
        $dbList->listOnlyInSingleTableMode = (bool)($this->modTSconfig['listOnlyInSingleTableView'] ?? false);
        $dbList->hideTables = ArrayUtility::stringValue($this->modTSconfig['hideTables'] ?? null);
        $dbList->hideTranslations = ArrayUtility::stringValue($this->modTSconfig['hideTranslations'] ?? null);
        $dbList->tableTSconfigOverTCA = $this->getTableTsConfigOverTca();
        $dbList->allowedNewTables = ArrayUtility::commaSeparatedList($this->modTSconfig['allowedNewTables'] ?? null);
        $dbList->deniedNewTables = ArrayUtility::commaSeparatedList($this->modTSconfig['deniedNewTables'] ?? null);
        /** @var array<string> $pageRecord */
        $pageRecord = $this->pageContext->pageRecord ?? [];
        $dbList->pageRow = $pageRecord;
        $dbList->modTSconfig = $this->modTSconfig;
        $siteLanguages = $this->pageContext->site->getAvailableLanguages($backendUser, false, $this->pageContext->pageId);
        $dbList->setLanguagesAllowedForUser($siteLanguages);
        $dbList->setOrphanedLanguageIds($this->orphanedLanguageIds);
        $clickTitleMode = trim(ArrayUtility::stringValue($this->modTSconfig['clickTitleMode'] ?? null));
        $dbList->clickTitleMode = $clickTitleMode === '' ? 'edit' : $clickTitleMode;
        $tableDisplayOrder = $this->modTSconfig['tableDisplayOrder'] ?? null;
        if (is_array($tableDisplayOrder)) {
            $dbList->setTableDisplayOrder($tableDisplayOrder);
        }
        return $dbList;
    }

    /**
     * Get records using DatabaseRecordList's query builder.
     *
     * This leverages TYPO3's native search functionality including searchLevels
     * and workspace handling. Uses the same API as the core list view.
     *
     * @param ServerRequestInterface $request The current request
     * @param string $tableName The table to query
     * @param int $pageId The current page ID
     * @param string $searchTerm The search term
     * @param int $searchLevels The search depth level
     * @param int $limit Maximum number of records to fetch (0 = no limit)
     * @param int $offset Number of records to skip (for pagination)
     * @return array<int, array<string, mixed>> Array of enriched record data
     */
    private function getRecordsUsingDbList(
        ServerRequestInterface $request,
        string $tableName,
        int $pageId,
        string $searchTerm,
        int $searchLevels,
        int $limit = 100,
        int $offset = 0,
        string $sortField = '',
        string $sortDirection = 'asc',
    ): array {
        $records = [];
        $recordsByIdentity = [];
        $workspaceId = $this->getCurrentWorkspaceId();
        $useWorkspaceReduction = $workspaceId > 0;

        try {
            // Create a properly initialized AlternativeDatabaseRecordList for this table.
            // Filters (via RecordFilterQueryListener) and workspace search, sorting,
            // move-pointer exclusion and pages language constraints are all evaluated
            // directly in SQL by AlternativeDatabaseRecordList::getQueryBuilder().
            $dbList = $this->createDatabaseRecordListForTable($tableName, $pageId, $searchTerm, $searchLevels, $request);
            $dbList->sortField = $sortField;
            $dbList->sortRev = strtolower($sortDirection) === 'desc';

            $queryBuilder = $dbList->getQueryBuilder(
                $tableName,
                ['*'],
                true,
                $offset,
                $limit,
            );
            $result = $queryBuilder->executeQuery();

            while ($row = $result->fetchAssociative()) {
                // Apply workspace overlay to get the correct version for the
                // current workspace. The -99 placeholder tells workspaceOL()
                // to read the active workspace id itself.
                BackendUtility::workspaceOL($tableName, $row, -99, true);

                // workspaceOL returns false/null if record is deleted in workspace or should not be shown
                if (!is_array($row)) {
                    continue;
                }

                $typedRow = ArrayUtility::stringKeyArray($row);
                $uid = ArrayUtility::intValue($typedRow['uid'] ?? null);
                $recordData = $this->recordGridDataProvider->buildRecordDataFromRow($tableName, $typedRow, $pageId);

                if ($useWorkspaceReduction) {
                    $identity = $this->recordSortingService->getWorkspaceRecordIdentity($typedRow, $uid);
                    $recordsByIdentity[$identity] = $recordData;
                } else {
                    $records[] = $recordData;
                }
            }
        } catch (\Exception $exception) {
            $this->logger->warning('Failed to load records for alternative record list view', [
                'table' => $tableName,
                'pageId' => $pageId,
                'exception' => $exception,
            ]);
        }

        if ($useWorkspaceReduction) {
            return array_values($recordsByIdentity);
        }

        return $records;
    }

    /**
     * Resolve the current workspace id via the Context aspect — the canonical
     * TYPO3 v14 API. Falls back to 0 (LIVE) when the aspect is missing.
     */
    private function getCurrentWorkspaceId(): int
    {
        $workspaceId = $this->context
            ->getPropertyFromAspect('workspace', 'id', 0);
        return is_numeric($workspaceId) ? (int)$workspaceId : 0;
    }

    /**
     * Get total count of records for a table, honoring search term and
     * active record filters by using the same DatabaseRecordList query
     * builder as getRecordsUsingDbList().
     */
    private function getRecordCountUsingDbList(
        string $tableName,
        int $pageId,
        string $searchTerm,
        int $searchLevels,
        ServerRequestInterface $request,
    ): int {
        try {
            $dbList = $this->createDatabaseRecordListForTable($tableName, $pageId, $searchTerm, $searchLevels, $request);
            $qb = $dbList->getQueryBuilder($tableName, ['uid'], false, 0, 0);
            $count = $qb->count('*')->executeQuery()->fetchOne();
            return is_numeric($count) ? (int)$count : 0;
        } catch (\Exception $exception) {
            $this->logger->warning('Failed to count records for alternative record list view', [
                'table' => $tableName,
                'pageId' => $pageId,
                'exception' => $exception,
            ]);
            return 0;
        }
    }

    /**
     * Render the multi-record-selection action buttons for a table.
     *
     * Generates the hidden action bar that appears when records are
     * selected via checkboxes. Uses TYPO3's Multi Record Selection API.
     *
     * @param string $tableName The database table
     * @param int $pageId The current page ID
     * @param string $viewMode The current view mode
     * @param ServerRequestInterface $request The current request
     * @return string Rendered HTML for the action buttons row
     * @param list<int> $currentRecordUids UIDs of currently rendered records
     * @param list<string> $displayColumnFields Field names of the currently displayed columns
     */
    private function renderMultiRecordSelectionActions(
        string $tableName,
        int $pageId,
        string $viewMode,
        ServerRequestInterface $request,
        Clipboard $clipboard,
        array $currentRecordUids = [],
        array $displayColumnFields = [],
    ): string {
        $dbList = $this->createDatabaseRecordListForTable($tableName, $pageId, '', 0, $request);
        $dbList->clipObj = $clipboard;
        $buttons = $dbList->renderMultiRecordSelectionActions($tableName, $currentRecordUids);

        if ($displayColumnFields === []) {
            return $buttons;
        }
        $languageService = $this->getLanguageService();

        $returnUrl = '';
        try {
            $returnUrlParams = array_replace(
                ['id' => $pageId, 'displayMode' => $viewMode, 'table' => $tableName],
                $this->requestParameterService->getPreservedListParameters($request),
            );
            $returnUrl = (string)$this->uriBuilder->buildUriFromRoute('records', $returnUrlParams);
        } catch (RouteNotFoundException) {
            $returnUrl = (string)$request->getUri();
        }

        // Edit columns action - only edit the currently displayed columns
        $editColumnsConfig = GeneralUtility::jsonEncodeForHtmlAttribute([
            'idField' => 'uid',
            'tableName' => $tableName,
            'returnUrl' => $returnUrl,
            'columnsOnly' => $displayColumnFields,
        ], true);
        $editColumnsButton = '<button type="button" class="btn btn-sm btn-default"'
            . ' data-multi-record-selection-action="edit"'
            . ' data-multi-record-selection-action-config="' . $editColumnsConfig . '">'
            . $this->iconFactory->getIcon('actions-document-open', IconSize::SMALL)->render()
            . ' ' . htmlspecialchars($languageService->sL('records_list_types.messages:action.editColumns'))
            . '</button>';

        if ($buttons === '') {
            return $editColumnsButton;
        }

        return $buttons . PHP_EOL . $editColumnsButton;
    }

    /**
     * Build structured table-heading data for Fluid rendering.
     *
     * @return array{label: string, recordCount: int, linkUrl: string, iconIdentifier: string}
     */
    private function buildTableHeading(
        string $tableName,
        int $recordCount,
        bool $isSingleTableMode,
        string $singleTableUrl,
        string $clearTableUrl,
        bool $disableSingleTableView,
    ): array {
        $lang = $this->getLanguageService();
        $tableTitle = $tableName;
        if ($this->tcaSchemaFactory->has($tableName)) {
            $resolvedTitle = $this->tcaSchemaFactory->get($tableName)->getTitle($lang->sL(...));
            $tableTitle = $resolvedTitle !== '' ? $resolvedTitle : $tableName;
        }

        $heading = [
            'label' => $tableTitle,
            'recordCount' => $recordCount,
            'linkUrl' => '',
            'linkTitle' => '',
            'iconIdentifier' => '',
        ];
        if ($disableSingleTableView || !$this->tcaSchemaFactory->has($tableName)) {
            return $heading;
        }

        $heading['linkUrl'] = $isSingleTableMode ? $clearTableUrl : $singleTableUrl;
        $heading['linkTitle'] = $lang->sL(
            'records_list_types.messages:' . ($isSingleTableMode ? 'table.collapse' : 'table.expand'),
        );
        $heading['iconIdentifier'] = $isSingleTableMode ? 'actions-view-table-collapse' : 'actions-view-table-expand';

        return $heading;
    }

    /**
     * Action buttons for the page-translations sub-list.
     *
     * Mirrors the classic List View header: column selector and
     * collapse/expand only (no new-record or download actions).
     *
     * @return array<string, string>
     */
    private function createPageTranslationActionButtons(
        AlternativeDatabaseRecordList $dbList,
        string $tableName,
        int $recordCount,
    ): array {
        $buttons = $dbList->getTableActions($tableName, $recordCount, false);

        return [
            'newRecordButton' => '',
            'downloadButton' => '',
            'columnSelectorButton' => $buttons['columnSelectorButton'],
            'collapseButton' => $buttons['collapseButton'],
        ];
    }

    /**
     * Get a human-readable label for a table.
     */
    private function getTableLabel(string $tableName): string
    {
        $tcaForTable = $this->tcaConfigurationService->getTcaForTable($tableName);
        $labelTitleVal = $tcaForTable['ctrl']['title'] ?? $tableName;
        $label = is_string($labelTitleVal) ? $labelTitleVal : $tableName;

        if (str_starts_with($label, 'LLL:')) {
            $langService = $this->getLanguageService();
            $translated = $langService->sL($label);
            $label = $translated !== '' ? $translated : $tableName;
        }

        return $label;
    }

    /**
     * Get the icon identifier for a table.
     */
    private function getTableIcon(string $tableName): string
    {
        $icon = $this->mapRecordTypeToIconIdentifier($tableName, []);
        return $icon !== '' ? $icon : 'mimetypes-x-content-text';
    }

    /**
     * @param array<string, mixed> $row
     */
    private function mapRecordTypeToIconIdentifier(string $tableName, array $row): string
    {
        if (!$this->tcaSchemaFactory->has($tableName)) {
            return '';
        }

        return $this->iconFactory->mapRecordTypeToIconIdentifier($tableName, $row, $this->tcaSchemaFactory->get($tableName));
    }

    /**
     * Get the number of items per page for a view mode.
     *
     * Resolution order:
     * 1. Per-type TSconfig: mod.web_list.viewMode.types.<type>.itemsPerPage
     * 2. Global TSconfig: mod.web_list.viewMode.itemsPerPage
     * 3. Built-in default: 100 (300 for compact mode)
     *
     * @param string $viewMode The view mode identifier
     * @param int $pageId The page ID for TSconfig resolution
     * @return int Number of items per page (0 = no pagination)
     */
    private function getItemsPerPage(string $viewMode, int $pageId): int
    {
        $tsConfig = BackendUtility::getPagesTSconfig($pageId);

        // 1. Per-type TSconfig
        $perType = ArrayUtility::valuePath(
            $tsConfig,
            ['mod.', 'web_list.', 'viewMode.', 'types.', $viewMode . '.', 'itemsPerPage'],
        );
        if ($perType !== null && is_numeric($perType)) {
            return max(0, (int)$perType);
        }

        // 2. Global TSconfig
        $global = ArrayUtility::valuePath($tsConfig, ['mod.', 'web_list.', 'viewMode.', 'itemsPerPage']);
        if ($global !== null && is_numeric($global)) {
            return max(0, (int)$global);
        }

        // 3. Built-in defaults
        return match ($viewMode) {
            'compact' => 300,
            default => 100,
        };
    }

    /**
     * Get the maximum number of records shown per table in multi-table mode.
     *
     * Resolution order:
     * 1. Per-type TSconfig: mod.web_list.viewMode.types.<type>.itemsLimitPerTable
     * 2. Global TSconfig: mod.web_list.viewMode.itemsLimitPerTable
     * 3. TYPO3 Core's mod.web_list.itemsLimitPerTable
     * 4. Built-in default: 20
     *
     * @param string $viewMode The view mode identifier
     * @param int $pageId The page ID for TSconfig resolution
     * @return int Number of records to show per table (default: 20)
     */
    private function getItemsLimitPerTable(string $viewMode, int $pageId): int
    {
        $tsConfig = BackendUtility::getPagesTSconfig($pageId);

        // 1. Per-type TSconfig
        $perTypeLimit = ArrayUtility::valuePath(
            $tsConfig,
            ['mod.', 'web_list.', 'viewMode.', 'types.', $viewMode . '.', 'itemsLimitPerTable'],
        );
        if ($perTypeLimit !== null && is_numeric($perTypeLimit)) {
            return max(1, (int)$perTypeLimit);
        }

        // 2. Global extension TSconfig
        $extLimit = ArrayUtility::valuePath($tsConfig, ['mod.', 'web_list.', 'viewMode.', 'itemsLimitPerTable']);
        if ($extLimit !== null && is_numeric($extLimit)) {
            return max(1, (int)$extLimit);
        }

        // 3. TYPO3 Core's itemsLimitPerTable
        $coreLimit = ArrayUtility::valuePath($tsConfig, ['mod.', 'web_list.', 'itemsLimitPerTable']);
        if ($coreLimit !== null && is_numeric($coreLimit)) {
            return max(1, (int)$coreLimit);
        }

        return 20;
    }

    /**
     * Build pagination objects for a table using TYPO3's Core Pagination API.
     *
     * Uses DatabasePaginator (extending AbstractPaginator) with SlidingWindowPagination
     * for consistent pagination handling across all view modes. This follows the same
     * pattern used in TYPO3 Core (e.g. LiveSearch) rather than custom array logic.
     *
     * The returned array contains the paginator and pagination objects for use in Fluid,
     * plus a pre-built currentUrl for page navigation links (matching the Core ListNavigation pattern).
     *
     * @param array<int, array<string, mixed>> $records The already-fetched records for the current page
     * @param int $totalRecords Total number of records across all pages
     * @param int $currentPage Current page number (1-based, like TYPO3 Core)
     * @param int $itemsPerPage Number of items per page
     * @param string $tableName The table name (for URL building)
     * @param int $pageId The TYPO3 page ID
     * @param string $viewMode The current view mode
     * @param ServerRequestInterface $request The current request
     * @return array{paginator: DatabasePaginator, pagination: SlidingWindowPagination, currentUrl: string}
     */
    private function buildPagination(
        array $records,
        int $totalRecords,
        int $currentPage,
        int $itemsPerPage,
        string $tableName,
        int $pageId,
        string $viewMode,
        ServerRequestInterface $request,
    ): array {
        $paginator = new DatabasePaginator($records, $totalRecords, $currentPage, $itemsPerPage);
        $pagination = new SlidingWindowPagination($paginator, 15);

        // Build the currentUrl for page navigation (same pattern as Core ListNavigation).
        // The Fluid template appends &pointer[<table>]=<pageNumber> to this URL.
        // Always include table in pagination URLs so clicking any pagination
        // link switches to single-table mode (matches TYPO3 Core behavior).
        $urlParams = array_replace(
            ['id' => $pageId, 'displayMode' => $viewMode],
            $this->requestParameterService->getPreservedListParameters($request),
        );
        $urlParams['table'] = $tableName;
        unset($urlParams['pointer']);

        $currentUrl = '';
        try {
            $currentUrl = (string)$this->uriBuilder->buildUriFromRoute('records', $urlParams);
        } catch (RouteNotFoundException) {
            // Ignore
        }

        return [
            'paginator' => $paginator,
            'pagination' => $pagination,
            'currentUrl' => $currentUrl,
        ];
    }

    /**
     * Translate a label key with a fallback value.
     * Avoids short ternary operator (?:) that PHPStan disallows.
     */
    /**
     * View model for the "nothing to show" panel: the reason the list is empty
     * plus, when the editor narrowed it down themselves, a way back out.
     *
     * @param array<string, mixed> $filterViewData
     * @return array{message: string, resetUrl: string, resetLabel: string}
     */
    private function buildEmptyState(
        bool $hasActiveFilters,
        string $searchTerm,
        array $filterViewData,
        bool $hasSavedExternalFilter = false,
    ): array {
        $lang = $this->getLanguageService();
        $isFiltered = $hasActiveFilters || $hasSavedExternalFilter;
        $key = match (true) {
            $isFiltered && $searchTerm !== '' => 'noRecords.filteredAndSearch',
            $isFiltered => 'noRecords.filtered',
            $searchTerm !== '' => 'noRecords.search',
            default => 'noRecords',
        };
        $canResetViaUrl = $hasActiveFilters || ($searchTerm !== '' && !$hasSavedExternalFilter);
        $clearUrl = ArrayUtility::stringValue($filterViewData['clearUrl'] ?? null);

        return [
            'message' => $lang->sL('records_list_types.messages:' . $key),
            'resetUrl' => $canResetViaUrl ? $clearUrl : '',
            'resetLabel' => $canResetViaUrl ? $lang->sL('records_list_types.messages:noRecords.resetAll') : '',
        ];
    }

    private function hasSavedExternalFilter(string $tableName, int $pageId): bool
    {
        return $this->filterProviderResolver->isRecordlistFilterActive($pageId)
            && $this->recordlistFilterState->hasSavedFilter($tableName);
    }

    /**
     * Render the page-translations sub-list using the active view mode
     * whenever the user selected grid/compact/teaser/custom. List mode
     * continues to use the parent's classic renderer so nothing changes
     * for editors who prefer the standard experience.
     *
     * @param array<int|string, mixed> $siteLanguages Site languages (same shape as parent)
     */
    #[\Override]
    protected function renderPageTranslations(DatabaseRecordList $dbList, array $siteLanguages): string
    {
        $request = $this->currentRequest;
        if (!$request instanceof ServerRequestInterface) {
            return parent::renderPageTranslations($dbList, $siteLanguages);
        }

        $pageId = $this->pageContext->pageId;
        $viewMode = $this->viewModeResolver->getActiveViewMode($request, $pageId, $this->table);

        if (!$dbList instanceof AlternativeDatabaseRecordList
            || $viewMode === 'list'
            || !$this->viewModeResolver->isModeAllowed($viewMode, $pageId)
            || $this->viewTypeRegistry->usesCorePageTranslations($viewMode, $pageId)
        ) {
            return parent::renderPageTranslations($dbList, $siteLanguages);
        }

        try {
            $custom = $this->renderPageTranslationsInViewMode($request, $dbList, $pageId, $viewMode);
            if ($custom !== '') {
                return $custom;
            }
        } catch (\Exception $exception) {
            $this->logger->warning('Failed to render page translations in alternative view mode; falling back to core renderer', [
                'pageId' => $pageId,
                'viewMode' => $viewMode,
                'exception' => $exception,
            ]);
        }

        return parent::renderPageTranslations($dbList, $siteLanguages);
    }

    /**
     * Render the page-translations list using the active alternative view
     * mode. Reuses the same `tableData` shape as the main list rendering
     * so every template (built-in and custom) renders it correctly.
     */
    private function renderPageTranslationsInViewMode(
        ServerRequestInterface $request,
        AlternativeDatabaseRecordList $dbList,
        int $pageId,
        string $viewMode,
    ): string {
        $tableName = 'pages';
        $viewConfig = $this->viewTypeRegistry->getViewType($viewMode, $pageId);
        if ($viewConfig === null) {
            return '';
        }

        $tableConfig = $this->gridConfigurationService->getTableConfig($tableName, $pageId);

        $records = $this->fetchPageTranslationRecords($pageId);
        if ($records === []) {
            return '';
        }

        $columnsConfig = $this->viewTypeRegistry->getDisplayColumnsConfig($viewMode, $pageId);
        $columnsArray = is_array($columnsConfig['columns'] ?? null) ? $columnsConfig['columns'] : [];
        $columnResolver = $this->displayColumnResolver;
        if ((bool)($columnsConfig['fromTCA'] ?? false)) {
            $displayColumns = $columnResolver->getDisplayColumns($tableName, ArrayUtility::stringKeyArray($this->modTSconfig));
        } elseif ($columnsArray !== []) {
            $displayColumns = $columnResolver->getSpecificDisplayColumns($tableName, $columnsArray, $tableConfig['descriptionField']);
        } else {
            $displayColumns = $columnResolver->getTeaserDisplayColumns($tableName, $tableConfig['descriptionField']);
        }

        $enrichedRecords = $this->viewEnrichmentService->enrichForAlternativeViews(
            $records,
            $displayColumns,
            $tableName,
            $this->createViewEnrichmentContext(isPageTranslationsList: true),
        );

        // Translated pages are themselves translation records; they don't
        // carry further translation slots, so mark every row as a regular
        // translation row in a single-table section.
        foreach ($enrichedRecords as &$record) {
            $record['translations'] = [];
            $record['translatedCount'] = 0;
            $record['untranslatedCount'] = 0;
            $record['isFreeTranslation'] = false;
        }
        unset($record);

        $enrichedRecords = $this->fieldPermissionService->sanitizeRecordsForView($tableName, $enrichedRecords);

        $recordCount = count($enrichedRecords);
        $headingLabel = $this->tcaConfigurationService->translateTcaLabel('core.core:pageTranslation', 'Page Translations');

        $actionButtons = $this->createPageTranslationActionButtons($dbList, $tableName, $recordCount);
        $sortableColumnHeaders = $this->listSortingViewFactory->getSortableColumnHeaders(
            $tableName,
            $displayColumns,
            '',
            'asc',
            $pageId,
            $viewMode,
            $request,
        );

        $this->pageRenderer
            ->loadJavaScriptModule('@typo3/backend/column-selector-button.js');

        $tableData = [[
            'tableName' => $tableName,
            'tableIdentifier' => 'pages_translated',
            'tableHeading' => [
                'label' => $headingLabel,
                'recordCount' => $recordCount,
                'linkUrl' => '',
                'linkTitle' => '',
                'iconIdentifier' => '',
            ],
            'tableLabel' => $headingLabel,
            'tableIcon' => $this->getTableIcon($tableName),
            'tableConfig' => $tableConfig,
            'filters' => [
                'visible' => false,
                'items' => [],
            ],
            'records' => $enrichedRecords,
            'hasThumbnails' => $this->recordGridDataProvider->recordsContainThumbnails($enrichedRecords),
            'recordCount' => $recordCount,
            'hasMore' => false,
            'hasActiveFilters' => false,
            'emptyState' => $this->buildEmptyState(false, '', []),
            'multiSelectEnabled' => false,
            'lastRecordUid' => '',
            'actionButtons' => $actionButtons,
            'sortingDropdown' => null,
            'sortingModeToggle' => null,
            'sortableColumnHeaders' => $sortableColumnHeaders,
            'bulkEditHeader' => null,
            'singleTableUrl' => '',
            'clearTableUrl' => '',
            'formActionUrl' => '',
            'displayColumns' => $displayColumns,
            'isFiltered' => false,
            'canReorder' => false,
            'sortField' => '',
            'sortDirection' => 'asc',
            'hasSortbyField' => false,
            'sortingMode' => 'field',
            'sortbyFieldName' => '',
            'paginator' => null,
            'pagination' => null,
            'paginationUrl' => '',
            'multiRecordSelectionActionsHtml' => '',
        ]];

        $templatePaths = $this->viewTypeRegistry->getTemplatePaths($viewMode, $pageId);
        $view = $this->viewFactory->create(new ViewFactoryData(
            templateRootPaths: $templatePaths['templateRootPaths'],
            partialRootPaths: $templatePaths['partialRootPaths'],
            layoutRootPaths: $templatePaths['layoutRootPaths'],
            request: $request,
        ));
        $view->assignMultiple([
            'pageId' => $pageId,
            'tableData' => $tableData,
            'currentTable' => $tableName,
            'searchTerm' => '',
            'viewMode' => $viewMode,
            'viewConfig' => $viewConfig,
            'clipboardEnabled' => false,
            'isPageTranslationsList' => true,
        ]);

        $html = $view->render($templatePaths['template']);

        // Make DOM ids and selection identifiers unique so the main `pages`
        // list (when present) and the translated-pages list can coexist on
        // the same screen without duplicate ids.
        $html = str_replace(
            ['id="t3-table-pages"', 'id="recordlist-pages"', 't3-table-pages'],
            ['id="t3-table-pages-translated"', 'id="recordlist-pages-translated"', 't3-table-pages-translated'],
            $html,
        );

        return '<div class="records-list-types-page-translations">' . $html . '</div>';
    }

    /**
     * Fetch translated page records on the current page and enrich them
     * via the data provider so they share the same shape as main-list
     * records.
     *
     * @return array<int, array<string, mixed>>
     */
    private function fetchPageTranslationRecords(int $pageId): array
    {
        $backendUser = $this->getBackendUserAuthentication();
        $workspaceId = $this->getCurrentWorkspaceId();
        $selectedLanguageIds = $this->pageContext->selectedLanguageIds;
        $queryBuilder = $this->connectionPool
            ->getQueryBuilderForTable('pages');
        $queryBuilder->getRestrictions()
            ->removeAll()
            ->add(GeneralUtility::makeInstance(DeletedRestriction::class))
            ->add(GeneralUtility::makeInstance(WorkspaceRestriction::class, $workspaceId));

        $rows = $queryBuilder
            ->select('*')
            ->from('pages')
            ->where(
                $queryBuilder->expr()->eq(
                    'l10n_parent',
                    $queryBuilder->createNamedParameter($pageId, ParameterType::INTEGER),
                ),
                $queryBuilder->expr()->gt(
                    'sys_language_uid',
                    $queryBuilder->createNamedParameter(0, ParameterType::INTEGER),
                ),
            )
            ->orderBy('sys_language_uid', 'ASC')
            ->executeQuery()
            ->fetchAllAssociative();

        $records = [];
        // In workspaces the query can return both the live row and its
        // versioned/moved counterpart for the same effective record. Key
        // the intermediate result by live identity so the overlay collapses
        // to a single row per record, mirroring the native list behavior.
        $recordsByIdentity = [];
        $useWorkspaceReduction = $workspaceId > 0;

        foreach ($rows as $row) {
            BackendUtility::workspaceOL('pages', $row, -99, true);
            if (!is_array($row)) {
                continue;
            }
            $languageIdRaw = $row['sys_language_uid'] ?? 0;
            $languageId = is_numeric($languageIdRaw) ? (int)$languageIdRaw : 0;
            if (!$backendUser->checkLanguageAccess($languageId)) {
                continue;
            }
            // Honour the docheader language selector while keeping page
            // translations in orphaned languages visible (matches core).
            if ($selectedLanguageIds !== []
                && !in_array($languageId, $selectedLanguageIds, true)
                && !in_array($languageId, $this->orphanedLanguageIds, true)
            ) {
                continue;
            }

            $typedRow = ArrayUtility::stringKeyArray($row);
            $recordData = $this->recordGridDataProvider->buildRecordDataFromRow('pages', $typedRow, $pageId);

            if ($useWorkspaceReduction) {
                $uidRaw = $typedRow['uid'] ?? 0;
                $uid = is_numeric($uidRaw) ? (int)$uidRaw : 0;
                $identity = $this->recordSortingService->getWorkspaceRecordIdentity($typedRow, $uid);
                $recordsByIdentity[$identity] = $recordData;
            } else {
                $records[] = $recordData;
            }
        }

        return $useWorkspaceReduction ? array_values($recordsByIdentity) : $records;
    }
}
