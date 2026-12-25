<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Tests\Unit\Utility;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Webconsulting\RecordsListTypes\Utility\AllowedViewModesUtility;

final class AllowedViewModesUtilityTest extends TestCase
{
    #[Test]
    public function returnsEmptyListWhenNothingIsConfigured(): void
    {
        self::assertSame([], AllowedViewModesUtility::fromPageTsConfig([]));
        self::assertSame([], AllowedViewModesUtility::fromPageTsConfig(['mod.' => ['web_list.' => []]]));
    }

    #[Test]
    public function readsViewModeAllowedAndTrimsValues(): void
    {
        $tsConfig = [
            'mod.' => [
                'web_list.' => [
                    'viewMode.' => ['allowed' => 'list, compact ,teaser'],
                ],
            ],
        ];

        self::assertSame(['list', 'compact', 'teaser'], AllowedViewModesUtility::fromPageTsConfig($tsConfig));
    }

    #[Test]
    public function ignoresRemovedPre20AllowedViewsKey(): void
    {
        $tsConfig = ['mod.' => ['web_list.' => ['allowedViews' => 'list,grid']]];

        self::assertSame([], AllowedViewModesUtility::fromPageTsConfig($tsConfig));
    }
}
