<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\EventListener;

use TYPO3\CMS\Backend\Controller\Event\RenderAdditionalContentToRecordListEvent;
use TYPO3\CMS\Core\Attribute\AsEventListener;
use TYPO3\CMS\Core\Page\PageRenderer;
use TYPO3\CMS\Core\View\ViewFactoryData;
use TYPO3\CMS\Core\View\ViewFactoryInterface;
use Webconsulting\RecordsListTypes\Service\PageAccessResolver;
use Webconsulting\RecordsListTypes\Service\RecordFilterStateService;
use Webconsulting\RecordsListTypes\Service\RecordFilterViewDataFactory;
use Webconsulting\RecordsListTypes\Service\ViewModeResolver;

#[AsEventListener(event: RenderAdditionalContentToRecordListEvent::class)]
final readonly class RecordFilterAdditionalContentListener
{
    public function __construct(
        private RecordFilterStateService $stateService,
        private RecordFilterViewDataFactory $viewDataFactory,
        private ViewModeResolver $viewModeResolver,
        private ViewFactoryInterface $viewFactory,
        private PageRenderer $pageRenderer,
        private PageAccessResolver $pageAccessResolver,
    ) {}

    public function __invoke(RenderAdditionalContentToRecordListEvent $event): void
    {
        $request = $event->getRequest();
        $pageId = $this->pageAccessResolver->resolveAccessibleLivePageIdFromPageContext($request->getAttribute('pageContext'));
        if ($pageId === null) {
            return;
        }

        $table = $this->stateService->getSelectedTable($request);
        if ($table === '') {
            return;
        }

        $viewMode = $this->viewModeResolver->getActiveViewMode($request, $pageId, $table);
        if ($viewMode !== 'list') {
            return;
        }

        $filters = $this->viewDataFactory->createForTable($table, $pageId, $viewMode, $request);
        $isVisible = (bool)($filters['visible'] ?? false);
        $hasActiveFilters = is_string($filters['activeFiltersJson'] ?? null) && $filters['activeFiltersJson'] !== '';
        if (!$isVisible && !$hasActiveFilters) {
            return;
        }

        if ($hasActiveFilters) {
            $this->pageRenderer->loadJavaScriptModule('@webconsulting/records-list-types/RecordFilters.js');
        }

        $view = $this->viewFactory->create(new ViewFactoryData(
            templateRootPaths: ['EXT:records_list_types/Resources/Private/Templates/'],
            partialRootPaths: ['EXT:records_list_types/Resources/Private/Partials/'],
            layoutRootPaths: ['EXT:records_list_types/Resources/Private/Layouts/'],
            request: $request,
        ));
        $view->assign('filters', $filters);
        $event->addContentAbove($view->render('RecordFilters'));
    }
}
