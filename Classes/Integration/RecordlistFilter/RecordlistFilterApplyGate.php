<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Integration\RecordlistFilter;

use Psr\Container\ContainerInterface;
use TYPO3\CMS\Backend\View\Event\ModifyDatabaseQueryForRecordListingEvent;
use TYPO3\CMS\Core\Attribute\AsEventListener;
use Webconsulting\RecordsListTypes\Service\RecordFilterProviderResolver;

/**
 * Replaces georgringer/recordlist-filter's `recordlist-filter/apply` listener
 * registration and delegates to it only when `recordlist_filter` is the active
 * filter provider for the listed page.
 */
#[AsEventListener(
    identifier: 'recordlist-filter/apply',
    event: ModifyDatabaseQueryForRecordListingEvent::class,
)]
final readonly class RecordlistFilterApplyGate
{
    private const string DELEGATE_SERVICE = 'GeorgRinger\\RecordlistFilter\\EventListener\\ApplyFilter';

    public function __construct(
        private RecordFilterProviderResolver $providerResolver,
        private ContainerInterface $container,
    ) {}

    public function __invoke(ModifyDatabaseQueryForRecordListingEvent $event): void
    {
        if (!$this->providerResolver->isRecordlistFilterActive($event->getPageId())) {
            return;
        }
        if (!$this->container->has(self::DELEGATE_SERVICE)) {
            return;
        }

        $delegate = $this->container->get(self::DELEGATE_SERVICE);
        if (is_callable($delegate)) {
            $delegate($event);
        }
    }
}
