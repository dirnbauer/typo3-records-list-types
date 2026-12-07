<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\EventListener;

use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Backend\View\Event\ModifyDatabaseQueryForRecordListingEvent;
use TYPO3\CMS\Core\Attribute\AsEventListener;
use Webconsulting\RecordsListTypes\Service\PageAccessResolver;
use Webconsulting\RecordsListTypes\Service\RecordFilterQueryService;
use Webconsulting\RecordsListTypes\Service\RecordFilterStateService;

#[AsEventListener(event: ModifyDatabaseQueryForRecordListingEvent::class)]
final readonly class RecordFilterQueryListener
{
    public function __construct(
        private RecordFilterQueryService $queryService,
        private RecordFilterStateService $stateService,
        private PageAccessResolver $pageAccessResolver,
    ) {}

    public function __invoke(ModifyDatabaseQueryForRecordListingEvent $event): void
    {
        $request = $GLOBALS['TYPO3_REQUEST'] ?? null;
        if (!$request instanceof ServerRequestInterface) {
            return;
        }

        $recordList = $event->getDatabaseRecordList();
        $table = $event->getTable();
        $pageId = $this->pageAccessResolver->resolveAccessibleLivePageId($event->getPageId());
        if ($pageId === null && $event->getPageId() === 0) {
            // A search from the root lists records for every user; the filters narrow that list too.
            $pageId = $this->pageAccessResolver->resolveListPageId($request);
        }
        if ($pageId === null) {
            return;
        }

        $applied = $this->queryService->applyActiveFilters(
            $event->getQueryBuilder(),
            $table,
            $pageId,
            $request,
            $recordList,
        );

        if (!$applied || !$this->stateService->isRecordsModuleRequest($request)) {
            return;
        }

        $activeValues = $this->queryService->resolveActiveFilterValues($table, $pageId, $request);
        if ($activeValues === []) {
            return;
        }

        $overrideParams = [
            RecordFilterStateService::VALUES_PARAMETER => [
                $table => $activeValues,
            ],
        ];
        if ($this->stateService->shouldShow($request)) {
            $overrideParams[RecordFilterStateService::SHOW_PARAMETER] = '1';
        }
        $recordList->setOverrideUrlParameters($overrideParams, $request);
    }
}
