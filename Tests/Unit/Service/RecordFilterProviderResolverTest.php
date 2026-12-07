<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Webconsulting\RecordsListTypes\Service\RecordFilterProviderResolver;

#[CoversClass(RecordFilterProviderResolver::class)]
final class RecordFilterProviderResolverTest extends TestCase
{
    /**
     * @param array<string, mixed> $filtersConfig
     */
    #[Test]
    #[DataProvider('providerCombinationDataProvider')]
    public function resolveEvaluatesEveryConfigurationCombination(
        array $filtersConfig,
        bool $recordlistFilterLoaded,
        string $expectedProvider,
    ): void {
        $resolver = $this->createResolver($filtersConfig, $recordlistFilterLoaded);

        self::assertSame($expectedProvider, $resolver->resolve(10));
        self::assertSame($expectedProvider === RecordFilterProviderResolver::PROVIDER_NATIVE, $resolver->isNativeActive(10));
        self::assertSame($expectedProvider === RecordFilterProviderResolver::PROVIDER_RECORDLIST_FILTER, $resolver->isRecordlistFilterActive(10));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, bool, string}>
     */
    public static function providerCombinationDataProvider(): iterable
    {
        yield 'defaults, extension loaded' => [[], true, RecordFilterProviderResolver::PROVIDER_NATIVE];
        yield 'defaults, extension not loaded' => [[], false, RecordFilterProviderResolver::PROVIDER_NATIVE];
        yield 'native, extension loaded' => [['provider' => 'native'], true, RecordFilterProviderResolver::PROVIDER_NATIVE];
        yield 'native, extension not loaded' => [['provider' => 'native'], false, RecordFilterProviderResolver::PROVIDER_NATIVE];
        yield 'recordlist_filter, extension loaded' => [['provider' => 'recordlist_filter'], true, RecordFilterProviderResolver::PROVIDER_RECORDLIST_FILTER];
        yield 'recordlist_filter, extension not loaded falls back to native' => [['provider' => 'recordlist_filter'], false, RecordFilterProviderResolver::PROVIDER_NATIVE];
        yield 'auto, extension loaded' => [['provider' => 'auto'], true, RecordFilterProviderResolver::PROVIDER_RECORDLIST_FILTER];
        yield 'auto, extension not loaded falls back to native' => [['provider' => 'auto'], false, RecordFilterProviderResolver::PROVIDER_NATIVE];
        yield 'unknown provider falls back to native' => [['provider' => 'something_else'], true, RecordFilterProviderResolver::PROVIDER_NATIVE];
        yield 'whitespace and case normalized' => [['provider' => '  Recordlist_Filter '], true, RecordFilterProviderResolver::PROVIDER_RECORDLIST_FILTER];
        yield 'enabled = 0 disables native' => [['enabled' => '0', 'provider' => 'native'], true, RecordFilterProviderResolver::PROVIDER_NONE];
        yield 'enabled = 0 disables recordlist_filter' => [['enabled' => '0', 'provider' => 'recordlist_filter'], true, RecordFilterProviderResolver::PROVIDER_NONE];
        yield 'enabled = 0 disables auto' => [['enabled' => '0', 'provider' => 'auto'], true, RecordFilterProviderResolver::PROVIDER_NONE];
        yield 'enabled = false disables filtering' => [['enabled' => 'false', 'provider' => 'recordlist_filter'], true, RecordFilterProviderResolver::PROVIDER_NONE];
        yield 'enabled = 1 with recordlist_filter' => [['enabled' => '1', 'provider' => 'recordlist_filter'], true, RecordFilterProviderResolver::PROVIDER_RECORDLIST_FILTER];
    }

    #[Test]
    public function recordlistFilterOptionsUseDocumentedDefaultsAndOverrides(): void
    {
        $defaults = $this->createResolver([], true);
        self::assertFalse($defaults->shouldHideAddonNote(10));
        self::assertTrue($defaults->shouldShowWorkspaceNotice(10));

        $overridden = $this->createResolver([
            'recordlistFilter.' => [
                'hideAddonNote' => '1',
                'workspaceNotice' => '0',
            ],
        ], true);
        self::assertTrue($overridden->shouldHideAddonNote(10));
        self::assertFalse($overridden->shouldShowWorkspaceNotice(10));
    }

    #[Test]
    public function negativePageIdIsClampedToZeroBeforeLoadingTsConfig(): void
    {
        $receivedPageId = null;
        $resolver = new RecordFilterProviderResolver(
            static function (int $pageId) use (&$receivedPageId): array {
                $receivedPageId = $pageId;
                return [];
            },
            static fn(): bool => true,
        );

        self::assertSame(RecordFilterProviderResolver::PROVIDER_NATIVE, $resolver->resolve(-5));
        self::assertSame(0, $receivedPageId);
    }

    /**
     * @param array<string, mixed> $filtersConfig
     */
    private function createResolver(array $filtersConfig, bool $recordlistFilterLoaded): RecordFilterProviderResolver
    {
        return new RecordFilterProviderResolver(
            static fn(): array => [
                'mod.' => [
                    'web_list.' => [
                        'filters.' => $filtersConfig,
                    ],
                ],
            ],
            static fn(string $extensionKey): bool => $extensionKey === RecordFilterProviderResolver::RECORDLIST_FILTER_EXTENSION_KEY && $recordlistFilterLoaded,
        );
    }
}
