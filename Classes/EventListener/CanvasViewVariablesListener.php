<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\EventListener;

use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Core\Attribute\AsEventListener;
use Webconsulting\RecordsListTypes\Constants;
use Webconsulting\RecordsListTypes\Event\ModifyRecordViewVariablesEvent;
use Webconsulting\RecordsListTypes\Service\Canvas\CanvasConfigurationService;
use Webconsulting\RecordsListTypes\Service\Canvas\CanvasZoneBuilder;
use Webconsulting\RecordsListTypes\Service\Canvas\RecordRelationGraphService;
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
    public function __construct(
        private CanvasConfigurationService $configurationService,
        private CanvasZoneBuilder $zoneBuilder,
        private RecordRelationGraphService $relationGraphService,
        private RecordFilterQueryService $recordFilterQueryService,
        private RecordListRequestParameterService $requestParameterService,
        private UriBuilder $uriBuilder,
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

        $event->setVariable('canvas', [
            'config' => [
                'pageId' => $pageId,
                'scope' => $isSingleTable ? $currentTable : '*',
                'isSingleTable' => $isSingleTable,
                'canArrange' => false,
                'hasSavedLayout' => false,
                'saveUrl' => '',
                'resetUrl' => '',
                'relationsMode' => $canvasConfig['relationsMode'],
                'positions' => new \stdClass(),
                'links' => $links,
            ],
            'zones' => $zones,
            'notices' => [],
            'listViewUrl' => $this->buildListViewUrl($pageId, $currentTable, $searchTerm),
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

    private function buildListViewUrl(int $pageId, string $table, string $searchTerm): string
    {
        $params = [
            'id' => $pageId,
            'displayMode' => Constants::DEFAULT_VIEW_MODE,
        ];
        if ($table !== '') {
            $params['table'] = $table;
        }
        if ($searchTerm !== '') {
            $params['searchTerm'] = $searchTerm;
        }

        try {
            return (string)$this->uriBuilder->buildUriFromRoute(Constants::MODULE_ROUTE, $params);
        } catch (\Exception) {
            return '';
        }
    }
}
