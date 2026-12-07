<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\EventListener;

use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Core\Attribute\AsEventListener;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Localization\LanguageService;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use Webconsulting\RecordsListTypes\Constants;
use Webconsulting\RecordsListTypes\Event\ModifyRecordViewVariablesEvent;
use Webconsulting\RecordsListTypes\Service\Canvas\CanvasConfigurationService;
use Webconsulting\RecordsListTypes\Service\Canvas\CanvasLayoutRepository;
use Webconsulting\RecordsListTypes\Service\Canvas\CanvasZoneBuilder;
use Webconsulting\RecordsListTypes\Service\Canvas\RecordRelationGraphService;
use Webconsulting\RecordsListTypes\Service\RecordFieldPermissionService;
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
        private RecordFieldPermissionService $fieldPermissionService,
    ) {}

    public function __invoke(ModifyRecordViewVariablesEvent $event): void
    {
        if ($event->getViewMode() !== 'canvas') {
            return;
        }

        $pageId = $event->getPageId();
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
        $layoutState = $this->resolveLayoutState($pageId, $scope, $canvasConfig['persistLayout'], $zones);
        $zones = $this->sanitizeZoneRawRecords($zones);

        $event->setVariable('canvas', [
            'config' => [
                'pageId' => $pageId,
                'scope' => $scope,
                'isSingleTable' => $isSingleTable,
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
            'listViewUrl' => $this->buildListViewUrl($pageId, $currentTable, $searchTerm, $request),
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

    private function buildListViewUrl(
        int $pageId,
        string $table,
        string $searchTerm,
        ServerRequestInterface $request,
    ): string {
        $params = array_replace(
            $this->requestParameterService->getPreservedListParameters($request),
            [
                'id' => $pageId,
                'displayMode' => Constants::DEFAULT_VIEW_MODE,
            ],
        );
        if ($table !== '') {
            $params['table'] = $table;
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

    /**
     * Strip unreadable exclude fields and password hashes from rawRecord
     * payloads inside Canvas zones before template assignment.
     *
     * @param list<array<string, mixed>> $zones
     * @return list<array<string, mixed>>
     */
    private function sanitizeZoneRawRecords(array $zones): array
    {
        foreach ($zones as $zoneIndex => $zone) {
            $tableName = ArrayUtility::stringValue($zone['tableName'] ?? null);
            if ($tableName === '') {
                continue;
            }
            if (is_array($zone['records'] ?? null)) {
                $zone['records'] = $this->sanitizeRecordList($tableName, $zone['records']);
            }
            if (is_array($zone['table'] ?? null) && is_array($zone['table']['records'] ?? null)) {
                $zone['table']['records'] = $this->sanitizeRecordList($tableName, $zone['table']['records']);
            }
            $zones[$zoneIndex] = $zone;
        }

        return $zones;
    }

    /**
     * @param array<mixed, mixed> $records
     * @return array<mixed, mixed>
     */
    private function sanitizeRecordList(string $tableName, array $records): array
    {
        foreach ($records as $recordIndex => $record) {
            if (!is_array($record)) {
                continue;
            }
            if (is_array($record['rawRecord'] ?? null)) {
                $record['rawRecord'] = $this->fieldPermissionService->filterRawRecordForView(
                    $tableName,
                    ArrayUtility::stringKeyArray($record['rawRecord']),
                );
            }
            if (is_array($record['translations'] ?? null)) {
                foreach ($record['translations'] as $slotIndex => $slot) {
                    if (is_array($slot) && is_array($slot['rawRecord'] ?? null)) {
                        $slot['rawRecord'] = $this->fieldPermissionService->filterRawRecordForView(
                            $tableName,
                            ArrayUtility::stringKeyArray($slot['rawRecord']),
                        );
                        $record['translations'][$slotIndex] = $slot;
                    }
                }
            }
            $records[$recordIndex] = $record;
        }

        return $records;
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

    private function getBackendUser(): ?BackendUserAuthentication
    {
        $user = $GLOBALS['BE_USER'] ?? null;

        return $user instanceof BackendUserAuthentication ? $user : null;
    }
}
