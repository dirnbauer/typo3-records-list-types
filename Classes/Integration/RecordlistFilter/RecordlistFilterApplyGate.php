<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Integration\RecordlistFilter;

use Psr\Container\ContainerInterface;
use TYPO3\CMS\Backend\View\Event\ModifyDatabaseQueryForRecordListingEvent;
use TYPO3\CMS\Core\Attribute\AsEventListener;
use TYPO3\CMS\Core\SingletonInterface;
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
final class RecordlistFilterApplyGate implements SingletonInterface
{
    private const string DELEGATE_SERVICE = 'GeorgRinger\\RecordlistFilter\\EventListener\\ApplyFilter';

    private bool $bypassed = false;

    public function __construct(
        private readonly RecordFilterProviderResolver $providerResolver,
        private readonly ContainerInterface $container,
    ) {}

    public function __invoke(ModifyDatabaseQueryForRecordListingEvent $event): void
    {
        if ($this->bypassed) {
            return;
        }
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

    /**
     * Execute a query-building callback without applying recordlist_filter's
     * saved conditions, while preserving every other list restriction.
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public function withoutApplying(callable $callback): mixed
    {
        $previous = $this->bypassed;
        $this->bypassed = true;
        try {
            return $callback();
        } finally {
            $this->bypassed = $previous;
        }
    }
}
