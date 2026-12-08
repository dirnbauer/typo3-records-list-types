<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\EventListener;

use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Attribute\AsEventListener;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Localization\LanguageService;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Pagination\PaginatorInterface;
use TYPO3\CMS\Core\Schema\TcaSchemaFactory;
use Webconsulting\RecordsListTypes\Constants;
use Webconsulting\RecordsListTypes\Event\ModifyRecordViewVariablesEvent;
use Webconsulting\RecordsListTypes\Service\Canvas\CanvasConfigurationService;
use Webconsulting\RecordsListTypes\Service\Canvas\CanvasLayoutRepository;
use Webconsulting\RecordsListTypes\Service\Canvas\CanvasZoneBuilder;
use Webconsulting\RecordsListTypes\Service\Canvas\RecordRelationGraphService;
use Webconsulting\RecordsListTypes\Service\PageAccessResolver;
use Webconsulting\RecordsListTypes\Service\RecordFilterQueryService;
use Webconsulting\RecordsListTypes\Service\RecordFilterStateService;
use Webconsulting\RecordsListTypes\Service\RecordListRequestParameterService;
use Webconsulting\RecordsListTypes\Utility\ArrayUtility;

/**
 * Provides the `canvas` view variable when rendering the built-in Canvas view.
 */
#[AsEventListener(
    identifier: 'records-list-types/canvas-view-variables',
    event: ModifyRecordViewVariablesEvent::class,
)]
final readonly class CanvasViewVariablesListener
{
    private const string LABEL_DOMAIN = 'records_list_types.messages';

    public function __construct(
        private CanvasConfigurationService $configurationService,
        private CanvasLayoutRepository $layoutRepository,
        private CanvasZoneBuilder $zoneBuilder,
        private RecordRelationGraphService $relationGraphService,
        private RecordFilterQueryService $recordFilterQueryService,
        private RecordListRequestParameterService $requestParameterService,
        private UriBuilder $uriBuilder,
        private LanguageServiceFactory $languageServiceFactory,
        private PageAccessResolver $pageAccessResolver,
        private Context $context,
        private TcaSchemaFactory $tcaSchemaFactory,
    ) {}

    public function __invoke(ModifyRecordViewVariablesEvent $event): void
    {
        if ($event->getViewMode() !== 'canvas') {
            return;
        }

        $requestedPageId = $event->getPageId();
        $resolvedPageId = $this->pageAccessResolver->resolveAccessibleLivePageId($requestedPageId);
        $pageId = $resolvedPageId ?? 0;
        $currentTable = $event->getTable();
        $isSingleTable = $currentTable !== '';
        $request = $event->getRequest();
        $searchTerm = ArrayUtility::stringValue($event->getVariable('searchTerm'));
        $rawTableData = $event->getVariable('tableData');
        $tableData = is_array($rawTableData) ? $rawTableData : [];

        $canvasConfig = $this->configurationService->getConfig($pageId);
        $disableSingleTableView = $canvasConfig['disableSingleTableView'];

        $zones = [];
        foreach ($tableData as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $typedEntry = ArrayUtility::stringKeyArray($entry);
            $tableName = ArrayUtility::stringValue($typedEntry['tableName'] ?? null);
            $filters = is_array($typedEntry['filters'] ?? null) ? $typedEntry['filters'] : [];
            $hasFilterItems = is_array($filters['items'] ?? null) && $filters['items'] !== [];

            $activeFilterCount = $tableName !== ''
                ? count($this->recordFilterQueryService->resolveActiveFilterValues($tableName, $pageId, $request))
                : 0;
            $filterUrl = (!$disableSingleTableView && $hasFilterItems && $tableName !== '')
                ? $this->buildFilterUrl($tableName, $pageId, $event->getViewMode(), $request)
                : '';

            $zones[] = $this->zoneBuilder->buildZone(
                $typedEntry,
                $isSingleTable,
                $disableSingleTableView,
                $filterUrl,
                $activeFilterCount,
            );
        }

        $links = [];
        if ($canvasConfig['relationsMode'] !== CanvasConfigurationService::RELATIONS_OFF) {
            $relationGraph = $this->relationGraphService->buildGraph($zones);
            $links = $relationGraph['links'];
            $zones = $this->relationGraphService->applyGraphToZones($zones, $relationGraph);
        }

        $scope = $isSingleTable ? $currentTable : '*';
        $layoutState = $resolvedPageId !== null
            ? $this->resolveLayoutState($resolvedPageId, $scope, $canvasConfig['persistLayout'], $zones)
            : [
                'canArrange' => false,
                'hasSavedLayout' => false,
                'saveUrl' => '',
                'resetUrl' => '',
                'positions' => new \stdClass(),
                'notices' => [],
            ];

        $backendUser = $this->getBackendUser();
        $backendUserId = $backendUser instanceof BackendUserAuthentication
            ? (int)($backendUser->user['uid'] ?? 0)
            : 0;
        $workspaceIdRaw = $this->context->getPropertyFromAspect('workspace', 'id', 0);
        $inWorkspace = is_numeric($workspaceIdRaw) && (int)$workspaceIdRaw > 0;
        $versionedTables = $this->resolveVersionedTables($zones);

        $event->setVariable('canvas', [
            'config' => [
                'userId' => $backendUserId,
                'pageId' => $resolvedPageId ?? 0,
                'scope' => $scope,
                'isSingleTable' => $isSingleTable,
                'inWorkspace' => $inWorkspace,
                'versionedTables' => $versionedTables,
                'canArrange' => $layoutState['canArrange'],
                'hasSavedLayout' => $layoutState['hasSavedLayout'],
                'saveUrl' => $layoutState['saveUrl'],
                'resetUrl' => $layoutState['resetUrl'],
                'relationsMode' => $canvasConfig['relationsMode'],
                'positions' => $layoutState['positions'],
                'links' => $links,
            ],
            'zones' => $zones,
            'notices' => $layoutState['notices'],
            'listViewUrl' => $this->buildListViewUrl($pageId, $currentTable, $searchTerm, $tableData, $request),
        ]);
    }

    private function buildFilterUrl(
        string $tableName,
        int $pageId,
        string $viewMode,
        ServerRequestInterface $request,
    ): string {
        $params = array_replace(
            $this->requestParameterService->getPreservedListParameters($request),
            [
                'id' => $pageId,
                'table' => $tableName,
                'displayMode' => $viewMode,
                RecordFilterStateService::SHOW_PARAMETER => '1',
            ],
        );
        unset($params['pointer']);

        try {
            return (string)$this->uriBuilder->buildUriFromRoute(Constants::MODULE_ROUTE, $params);
        } catch (\Exception) {
            return '';
        }
    }

    /**
     * Build the "List view" switch URL for core's classic RecordListController.
     *
     * Core's List view reads scalar `pointer`, `sortField`, and `sortRev`
     * parameters rather than the per-table array parameters (`pointer[table]`,
     * `sort[table][field]`, `sortingMode[table]`) used by alternative views.
     * In single-table mode, translate the active table's already-validated
     * sorting and page number from `$tableData` into core's scalar format.
     *
     * @param array<mixed, mixed> $tableData
     */
    private function buildListViewUrl(
        int $pageId,
        string $table,
        string $searchTerm,
        array $tableData,
        ServerRequestInterface $request,
    ): string {
        $params = array_replace(
            $this->requestParameterService->getPreservedListParameters($request),
            [
                'id' => $pageId,
                'displayMode' => Constants::DEFAULT_VIEW_MODE,
            ],
        );
        unset($params['pointer'], $params['sort'], $params['sortingMode'], $params['sortField'], $params['sortRev']);

        if ($table !== '') {
            $params['table'] = $table;
            $activeEntry = $this->findTableDataEntry($tableData, $table);
            if ($activeEntry !== null) {
                $sortingMode = ArrayUtility::stringValue($activeEntry['sortingMode'] ?? null);
                $hasSortbyField = (bool)($activeEntry['hasSortbyField'] ?? false);
                $sortField = ArrayUtility::stringValue($activeEntry['sortField'] ?? null);
                $sortDirection = strtolower(ArrayUtility::stringValue($activeEntry['sortDirection'] ?? null));
                // Core's List view shows the manual order ascending without any
                // parameter; only a reversed manual order has to be passed on.
                $isManualOrder = $sortingMode === 'manual' && $hasSortbyField;
                if ($sortField !== '' && (!$isManualOrder || $sortDirection === 'desc')) {
                    $params['sortField'] = $sortField;
                    $params['sortRev'] = $sortDirection === 'desc' ? '1' : '0';
                }

                $paginator = $activeEntry['paginator'] ?? null;
                if ($paginator instanceof PaginatorInterface) {
                    $firstItemIndex = max(0, $paginator->getKeyOfFirstPaginatedItem());
                    $listItemsPerPage = $this->getCoreSingleTableItemsPerPage($pageId);
                    $listPage = intdiv($firstItemIndex, $listItemsPerPage) + 1;
                    if ($listPage > 1) {
                        $params['pointer'] = (string)$listPage;
                    }
                }
            }
        } else {
            unset($params['table']);
        }
        if ($searchTerm !== '' && !isset($params['searchTerm'])) {
            $params['searchTerm'] = $searchTerm;
        }

        try {
            return (string)$this->uriBuilder->buildUriFromRoute(Constants::MODULE_ROUTE, $params);
        } catch (\Exception) {
            return '';
        }
    }

    /**
     * @param array<mixed, mixed> $tableData
     * @return array<string, mixed>|null
     */
    private function findTableDataEntry(array $tableData, string $tableName): ?array
    {
        foreach ($tableData as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $typedEntry = ArrayUtility::stringKeyArray($entry);
            if (ArrayUtility::stringValue($typedEntry['tableName'] ?? null) === $tableName) {
                return $typedEntry;
            }
        }

        return null;
    }

    /**
     * @param list<array<string, mixed>> $zones
     * @return array{
     *     canArrange: bool,
     *     hasSavedLayout: bool,
     *     saveUrl: string,
     *     resetUrl: string,
     *     positions: \stdClass|array<string, array{0: int, 1: int}>,
     *     notices: list<array{severity: string, text: string, links: list<array{label: string, url: string}>}>,
     * }
     */
    private function resolveLayoutState(
        int $pageId,
        string $scope,
        bool $persistLayout,
        array $zones,
    ): array {
        $emptyState = [
            'canArrange' => false,
            'hasSavedLayout' => false,
            'saveUrl' => '',
            'resetUrl' => '',
            'positions' => new \stdClass(),
            'notices' => [],
        ];

        if (!$persistLayout) {
            return $emptyState;
        }

        $backendUser = $this->getBackendUser();
        $backendUserId = $backendUser instanceof BackendUserAuthentication
            ? (int)($backendUser->user['uid'] ?? 0)
            : 0;
        if (!$backendUser instanceof BackendUserAuthentication || $backendUserId <= 0) {
            return $emptyState;
        }

        $isAdmin = $backendUser->isAdmin();
        if ($pageId === 0 && !$isAdmin) {
            return $emptyState;
        }

        $stored = $this->layoutRepository->load($backendUserId, $pageId, $scope);
        if (!$stored['persistent']) {
            if ($isAdmin) {
                $emptyState['notices'][] = [
                    'severity' => 'warning',
                    'text' => $this->translate('canvasLayout.notice.schemaMissing'),
                    'links' => [],
                ];
            }

            return $emptyState;
        }

        $saveUrl = $this->buildAjaxRouteUrl(Constants::AJAX_ROUTE_CANVAS_LAYOUT_SAVE);
        $resetUrl = $this->buildAjaxRouteUrl(Constants::AJAX_ROUTE_CANVAS_LAYOUT_RESET);
        $visiblePositions = $this->filterPositionsForVisibleCards($stored['positions'], $zones);

        return [
            'canArrange' => $saveUrl !== '' && $resetUrl !== '',
            'hasSavedLayout' => $stored['hasSavedLayout'],
            'saveUrl' => $saveUrl,
            'resetUrl' => $resetUrl,
            'positions' => $visiblePositions === [] ? new \stdClass() : $visiblePositions,
            'notices' => [],
        ];
    }

    /**
     * @param array<string, array{0: int, 1: int}> $storedPositions
     * @param list<array<string, mixed>> $zones
     * @return array<string, array{0: int, 1: int}>
     */
    private function filterPositionsForVisibleCards(array $storedPositions, array $zones): array
    {
        if ($storedPositions === []) {
            return [];
        }

        $visible = [];
        foreach ($zones as $zone) {
            $records = is_array($zone['records'] ?? null) ? $zone['records'] : [];
            foreach ($records as $record) {
                if (!is_array($record)) {
                    continue;
                }
                $cardId = ArrayUtility::stringValue($record['cardId'] ?? null);
                if ($cardId !== '' && isset($storedPositions[$cardId])) {
                    $visible[$cardId] = $storedPositions[$cardId];
                }
            }
        }

        return $visible;
    }

    private function buildAjaxRouteUrl(string $routeIdentifier): string
    {
        try {
            return (string)$this->uriBuilder->buildUriFromRoute($routeIdentifier);
        } catch (\Exception) {
            return '';
        }
    }

    private function translate(string $key): string
    {
        $lang = $GLOBALS['LANG'] ?? null;
        if ($lang instanceof LanguageService) {
            $languageService = $lang;
        } else {
            $backendUser = $this->getBackendUser();
            $languageService = $backendUser instanceof BackendUserAuthentication
                ? $this->languageServiceFactory->createFromUserPreferences($backendUser)
                : $this->languageServiceFactory->create('en');
        }

        $translated = $languageService->translate($key, self::LABEL_DOMAIN);

        return is_string($translated) || $translated instanceof \Stringable ? (string)$translated : '';
    }

    /**
     * Core's single-table page size (`mod.web_list.itemsLimitSingleTable`),
     * matching DatabaseRecordList's default of 100.
     */
    private function getCoreSingleTableItemsPerPage(int $pageId): int
    {
        $tsConfig = BackendUtility::getPagesTSconfig($pageId);
        $configured = ArrayUtility::valuePath($tsConfig, ['mod.', 'web_list.', 'itemsLimitSingleTable']);
        if ($configured !== null && is_numeric($configured)) {
            return max(1, (int)$configured);
        }

        return 100;
    }

    /**
     * Tables among the rendered zones that support TYPO3 workspace versioning.
     *
     * @param list<array<string, mixed>> $zones
     * @return list<string>
     */
    private function resolveVersionedTables(array $zones): array
    {
        $versioned = [];
        foreach ($zones as $zone) {
            $tableName = ArrayUtility::stringValue($zone['tableName'] ?? null);
            if ($tableName !== ''
                && !in_array($tableName, $versioned, true)
                && $this->tcaSchemaFactory->has($tableName)
                && $this->tcaSchemaFactory->get($tableName)->isWorkspaceAware()
            ) {
                $versioned[] = $tableName;
            }
        }

        return $versioned;
    }

    private function getBackendUser(): ?BackendUserAuthentication
    {
        $user = $GLOBALS['BE_USER'] ?? null;

        return $user instanceof BackendUserAuthentication ? $user : null;
    }
}
