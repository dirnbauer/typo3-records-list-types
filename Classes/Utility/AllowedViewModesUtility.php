<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Utility;

/**
 * Resolves the allowed view modes from Page TSconfig (`mod.web_list.viewMode.allowed`).
 */
final class AllowedViewModesUtility
{
    /**
     * @param array<mixed> $tsConfig Full Page TSconfig array
     * @return list<string> Configured view mode identifiers; empty when nothing is configured
     */
    public static function fromPageTsConfig(array $tsConfig): array
    {
        $value = ArrayUtility::valuePath($tsConfig, ['mod.', 'web_list.', 'viewMode.', 'allowed']);

        return ArrayUtility::commaSeparatedList($value);
    }
}
