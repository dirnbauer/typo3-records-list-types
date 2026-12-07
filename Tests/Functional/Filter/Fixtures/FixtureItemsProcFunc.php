<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Tests\Functional\Filter\Fixtures;

/**
 * itemsProcFunc of the fixture table: the select options exist only at
 * runtime, TCA "items" stays empty.
 */
final class FixtureItemsProcFunc
{
    /**
     * @param array<string, mixed> $parameters
     */
    public function addLevels(array &$parameters): void
    {
        $items = is_array($parameters['items'] ?? null) ? $parameters['items'] : [];
        $items[] = ['label' => 'Low', 'value' => 'low'];
        $items[] = ['label' => 'High', 'value' => 'high'];
        $parameters['items'] = $items;
    }
}
