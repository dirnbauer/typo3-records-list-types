<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Tests\Functional\Filter;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Utility\ExtensionManagementUtility;
use Webconsulting\RecordsListTypes\Integration\RecordlistFilter\RecordlistFilterApplyGate;
use Webconsulting\RecordsListTypes\Integration\RecordlistFilter\RecordlistFilterRenderGate;
use Webconsulting\RecordsListTypes\Service\RecordFilterProviderResolver;

/**
 * Verifies graceful fallback to native filters when georgringer/recordlist-filter
 * is not active in the TYPO3 instance.
 */
#[CoversClass(RecordFilterProviderResolver::class)]
#[CoversClass(RecordlistFilterApplyGate::class)]
#[CoversClass(RecordlistFilterRenderGate::class)]
final class FilterProviderWithoutRecordlistFilterTest extends AbstractRecordFilterTestCase
{
    #[Test]
    public function recordlistFilterAndAutoProvidersFallBackToNativeWhenExtensionIsNotLoaded(): void
    {
        self::assertFalse(ExtensionManagementUtility::isLoaded('recordlist_filter'));

        $this->add('tt_content', 'alpha', ['header' => 'Alpha story']);
        $this->add('tt_content', 'beta', ['header' => 'Beta story']);

        foreach (['recordlist_filter', 'auto'] as $configuredProvider) {
            $this->setPageTsConfig(self::STORAGE, 'mod.web_list.filters.provider = ' . $configuredProvider);

            self::assertSame(
                RecordFilterProviderResolver::PROVIDER_NATIVE,
                $this->get(RecordFilterProviderResolver::class)->resolve(self::STORAGE),
            );

            $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', 'grid', ['title' => 'Alpha']));

            $this->assertListedAndCounted(['alpha'], $list, 'tt_content');
            self::assertTrue($list->hasFilterPanel());
            self::assertSame(0, $list->count('recordlist-filter-editor'));
        }
    }
}
