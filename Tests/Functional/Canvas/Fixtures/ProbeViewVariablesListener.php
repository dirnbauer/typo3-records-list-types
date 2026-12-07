<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Tests\Functional\Canvas\Fixtures;

use Webconsulting\RecordsListTypes\Event\ModifyRecordViewVariablesEvent;

/**
 * Test listener proving that third-party extensions can attach variables to
 * any alternative view mode via ModifyRecordViewVariablesEvent.
 */
final class ProbeViewVariablesListener
{
    public function __invoke(ModifyRecordViewVariablesEvent $event): void
    {
        if ($event->getViewMode() !== 'grid') {
            return;
        }

        $event->setVariable(
            'eventProbeValue',
            sprintf('probe:%s:%d:%s', $event->getViewMode(), $event->getPageId(), $event->getTable()),
        );
    }
}
