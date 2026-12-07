<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Integration\RecordlistFilter;

use GeorgRinger\RecordlistFilter\Event\ModifyEditorAttributesEvent;
use TYPO3\CMS\Core\Attribute\AsEventListener;
use TYPO3\CMS\Core\Http\Uri;
use Webconsulting\RecordsListTypes\Service\RecordFilterProviderResolver;

/**
 * Enriches georgringer/recordlist-filter's editor element attributes:
 * - adds the page id (`id`) to `save-url` so the route-guard middleware can
 *   verify page access and the resolved filter provider on save requests;
 * - blanks `premium-url` when `mod.web_list.filters.recordlistFilter.hideAddonNote = 1`.
 */
#[AsEventListener(
    identifier: 'records-list-types/recordlist-filter/editor-attributes',
    event: 'GeorgRinger\\RecordlistFilter\\Event\\ModifyEditorAttributesEvent',
)]
final readonly class RecordlistFilterEditorAttributesListener
{
    public function __construct(
        private RecordFilterProviderResolver $providerResolver,
    ) {}

    public function __invoke(object $event): void
    {
        if (!$event instanceof ModifyEditorAttributesEvent) {
            return;
        }

        $pageId = $event->getPageId();
        $attributes = $event->getAttributes();

        $saveUrl = $attributes['save-url'] ?? '';
        if ($saveUrl !== '') {
            $event->setAttribute('save-url', $this->withPageId($saveUrl, $pageId));
        }

        if (
            array_key_exists('premium-url', $attributes)
            && $this->providerResolver->shouldHideAddonNote($pageId)
        ) {
            $event->setAttribute('premium-url', '');
        }
    }

    private function withPageId(string $url, int $pageId): string
    {
        $uri = new Uri($url);
        parse_str($uri->getQuery(), $query);
        $query['id'] = (string)$pageId;

        return (string)$uri->withQuery(http_build_query($query));
    }
}
