<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Integration\RecordlistFilter;

use Psr\Container\ContainerInterface;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Backend\Context\PageContext;
use TYPO3\CMS\Backend\Controller\Event\RenderAdditionalContentToRecordListEvent;
use TYPO3\CMS\Core\Attribute\AsEventListener;
use Webconsulting\RecordsListTypes\Service\PageAccessResolver;
use Webconsulting\RecordsListTypes\Service\RecordFilterProviderResolver;
use Webconsulting\RecordsListTypes\Service\ViewModeResolver;
use Webconsulting\RecordsListTypes\Utility\ArrayUtility;

/**
 * Replaces georgringer/recordlist-filter's `recordlist-filter/render` listener
 * registration and gates it by page accessibility, resolved filter provider,
 * and active view mode.
 *
 * In classic List View or any single-table view, delegates to recordlist_filter's
 * own render listener with the validated PageContext page id. In multi-table
 * alternative views, skips its script (which relies on Core's table markup) and
 * renders a saved-filter notice instead. Adds the workspace notice whenever
 * applicable.
 */
#[AsEventListener(
    identifier: 'recordlist-filter/render',
    event: RenderAdditionalContentToRecordListEvent::class,
)]
final readonly class RecordlistFilterRenderGate
{
    private const string DELEGATE_SERVICE = 'GeorgRinger\\RecordlistFilter\\EventListener\\RenderFilter';

    public function __construct(
        private RecordFilterProviderResolver $providerResolver,
        private ViewModeResolver $viewModeResolver,
        private RecordlistFilterNoticeRenderer $noticeRenderer,
        private PageAccessResolver $pageAccessResolver,
        private ContainerInterface $container,
    ) {}

    public function __invoke(RenderAdditionalContentToRecordListEvent $event): void
    {
        $request = $event->getRequest();
        $pageContext = $request->getAttribute('pageContext');
        if (!$pageContext instanceof PageContext) {
            return;
        }
        $pageId = $this->pageAccessResolver->resolveAccessibleLivePageIdFromPageContext($pageContext);
        if ($pageId === null) {
            return;
        }
        if (!$this->providerResolver->isRecordlistFilterActive($pageId)) {
            return;
        }

        $params = ArrayUtility::mergedRequestParameters($request);
        $table = trim(ArrayUtility::stringValue($params['table'] ?? null));
        $viewMode = $this->viewModeResolver->getActiveViewMode($request, $pageId, $table);
        $isAlternativeView = $viewMode !== 'list' && $this->viewModeResolver->isModeAllowed($viewMode, $pageId);

        if ($table !== '' || !$isAlternativeView) {
            if ($this->container->has(self::DELEGATE_SERVICE)) {
                $delegate = $this->container->get(self::DELEGATE_SERVICE);
                if (is_callable($delegate)) {
                    $normalizedRequest = $this->withNormalizedPageId($request, $pageId);
                    $delegateEvent = new RenderAdditionalContentToRecordListEvent($normalizedRequest);
                    $delegate($delegateEvent);
                    $above = $this->correctHasRecordsAttributes(
                        $delegateEvent->getAdditionalContentAbove(),
                        $normalizedRequest,
                        $pageContext,
                        $pageId,
                    );
                    if ($above !== '') {
                        $event->addContentAbove($above);
                    }
                    $below = $this->correctHasRecordsAttributes(
                        $delegateEvent->getAdditionalContentBelow(),
                        $normalizedRequest,
                        $pageContext,
                        $pageId,
                    );
                    if ($below !== '') {
                        $event->addContentBelow($below);
                    }
                }
            }
        } else {
            $overviewNotice = $this->noticeRenderer->renderOverviewSavedFilterNotice($request, $pageContext, $viewMode, $pageId);
            if ($overviewNotice !== '') {
                $event->addContentAbove($overviewNotice);
            }
        }

        $workspaceNotice = $this->noticeRenderer->renderWorkspaceNotice($pageId, $table);
        if ($workspaceNotice !== '') {
            $event->addContentAbove($workspaceNotice);
        }
    }

    /**
     * Reconcile the `has-records` attribute on compact `<recordlist-filter-editor>`
     * elements rendered by georgringer/recordlist-filter with this extension's
     * permission-aware visibility check so unreadable child pages, hidden tables,
     * or foreign-workspace rows are never revealed through the "no record matches"
     * notice in classic List view.
     */
    private function correctHasRecordsAttributes(
        string $html,
        ServerRequestInterface $request,
        PageContext $pageContext,
        int $pageId,
    ): string {
        if ($html === '' || !str_contains($html, '<recordlist-filter-editor')) {
            return $html;
        }

        $document = \Dom\HTMLDocument::createFromString(
            '<!DOCTYPE html><html><body>' . $html . '</body></html>',
            LIBXML_NOERROR,
            'UTF-8',
        );
        $editors = [];
        $tables = [];
        foreach ($document->querySelectorAll('recordlist-filter-editor[compact], recordlist-filter-editor[has-records]') as $element) {
            if (!$element instanceof \Dom\Element) {
                continue;
            }
            $editors[] = $element;
            $tableName = trim((string)$element->getAttribute('table'));
            if ($tableName !== '') {
                $tables[] = $tableName;
            }
        }

        if ($editors === []) {
            return $html;
        }

        $visibleByTable = $this->noticeRenderer->resolveVisibleTablesWithRecords($request, $pageContext, $tables, $pageId);

        foreach ($editors as $element) {
            $tableName = trim((string)$element->getAttribute('table'));
            $hasVisibleRecords = $tableName !== '' && ($visibleByTable[$tableName] ?? false);
            if ($hasVisibleRecords && $element->hasAttribute('compact')) {
                $element->setAttribute('has-records', '');
            } else {
                $element->removeAttribute('has-records');
            }
        }

        return $document->body instanceof \Dom\HTMLElement ? $document->body->innerHTML : $html;
    }

    /**
     * Ensure the delegated listener reads the exact validated PageContext page
     * id even if query string and POST body carried conflicting `id` values.
     */
    private function withNormalizedPageId(ServerRequestInterface $request, int $pageId): ServerRequestInterface
    {
        $queryParams = $request->getQueryParams();
        $queryParams['id'] = (string)$pageId;
        $normalized = $request->withQueryParams($queryParams);

        $parsedBody = $normalized->getParsedBody();
        if (is_array($parsedBody) && array_key_exists('id', $parsedBody)) {
            $parsedBody['id'] = (string)$pageId;
            $normalized = $normalized->withParsedBody($parsedBody);
        }

        return $normalized;
    }
}
