<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Integration\RecordlistFilter;

use Psr\Container\ContainerInterface;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Backend\Context\PageContext;
use TYPO3\CMS\Backend\Controller\Event\RenderAdditionalContentToRecordListEvent;
use TYPO3\CMS\Core\Attribute\AsEventListener;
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
        private ContainerInterface $container,
    ) {}

    public function __invoke(RenderAdditionalContentToRecordListEvent $event): void
    {
        $request = $event->getRequest();
        $pageContext = $request->getAttribute('pageContext');
        if (!$pageContext instanceof PageContext || !$pageContext->isAccessible()) {
            return;
        }

        $pageId = $pageContext->pageId;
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
                    $delegateEvent = new RenderAdditionalContentToRecordListEvent(
                        $this->withNormalizedPageId($request, $pageId),
                    );
                    $delegate($delegateEvent);
                    if ($delegateEvent->getAdditionalContentAbove() !== '') {
                        $event->addContentAbove($delegateEvent->getAdditionalContentAbove());
                    }
                    if ($delegateEvent->getAdditionalContentBelow() !== '') {
                        $event->addContentBelow($delegateEvent->getAdditionalContentBelow());
                    }
                }
            }
        } else {
            $overviewNotice = $this->noticeRenderer->renderOverviewSavedFilterNotice($request, $pageContext, $viewMode);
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
