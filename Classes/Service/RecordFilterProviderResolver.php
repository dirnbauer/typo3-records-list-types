<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Service;

use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\SingletonInterface;
use TYPO3\CMS\Core\Utility\ExtensionManagementUtility;
use Webconsulting\RecordsListTypes\Utility\ArrayUtility;

/**
 * Resolves the active record-filter provider and provider-specific options for a page.
 *
 * Reads Page TSconfig via Core's standard lookup so User TSconfig overrides
 * under `page.mod.web_list.filters.*` apply automatically.
 */
final readonly class RecordFilterProviderResolver implements SingletonInterface
{
    public const string PROVIDER_NATIVE = 'native';
    public const string PROVIDER_RECORDLIST_FILTER = 'recordlist_filter';
    public const string PROVIDER_AUTO = 'auto';
    public const string PROVIDER_NONE = 'none';
    public const string RECORDLIST_FILTER_EXTENSION_KEY = 'recordlist_filter';

    /**
     * @param (\Closure(int): array<mixed, mixed>)|null $pageTsConfigLoader
     * @param (\Closure(string): bool)|null $extensionLoadedChecker
     */
    public function __construct(
        private ?\Closure $pageTsConfigLoader = null,
        private ?\Closure $extensionLoadedChecker = null,
    ) {}

    /**
     * @return 'native'|'recordlist_filter'|'none'
     */
    public function resolve(int $pageId): string
    {
        $config = $this->getFilterTsConfig($pageId);
        if (!$this->parseBoolean($config['enabled'] ?? '1')) {
            return self::PROVIDER_NONE;
        }

        $configured = strtolower(trim(ArrayUtility::stringValue($config['provider'] ?? null)));

        return match ($configured) {
            self::PROVIDER_RECORDLIST_FILTER, self::PROVIDER_AUTO => $this->isRecordlistFilterLoaded()
                ? self::PROVIDER_RECORDLIST_FILTER
                : self::PROVIDER_NATIVE,
            default => self::PROVIDER_NATIVE,
        };
    }

    public function isNativeActive(int $pageId): bool
    {
        return $this->resolve($pageId) === self::PROVIDER_NATIVE;
    }

    public function isRecordlistFilterActive(int $pageId): bool
    {
        return $this->resolve($pageId) === self::PROVIDER_RECORDLIST_FILTER;
    }

    public function isRecordlistFilterLoaded(): bool
    {
        if ($this->extensionLoadedChecker !== null) {
            return ($this->extensionLoadedChecker)(self::RECORDLIST_FILTER_EXTENSION_KEY);
        }

        return ExtensionManagementUtility::isLoaded(self::RECORDLIST_FILTER_EXTENSION_KEY);
    }

    public function shouldHideAddonNote(int $pageId): bool
    {
        $options = $this->getRecordlistFilterOptions($pageId);

        return $this->parseBoolean($options['hideAddonNote'] ?? '0');
    }

    public function shouldShowWorkspaceNotice(int $pageId): bool
    {
        $options = $this->getRecordlistFilterOptions($pageId);

        return $this->parseBoolean($options['workspaceNotice'] ?? '1');
    }

    /**
     * @return array<string, mixed>
     */
    private function getFilterTsConfig(int $pageId): array
    {
        $tsConfig = $this->pageTsConfigLoader !== null
            ? ($this->pageTsConfigLoader)(max(0, $pageId))
            : BackendUtility::getPagesTSconfig(max(0, $pageId));

        return ArrayUtility::arrayPath($tsConfig, ['mod.', 'web_list.', 'filters.']);
    }

    /**
     * @return array<string, mixed>
     */
    private function getRecordlistFilterOptions(int $pageId): array
    {
        return ArrayUtility::arrayPath($this->getFilterTsConfig($pageId), ['recordlistFilter.']);
    }

    private function parseBoolean(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value)) {
            return $value !== 0;
        }
        if (!is_scalar($value)) {
            return false;
        }

        return !in_array(strtolower(trim((string)$value)), ['0', 'false', 'no', 'off', ''], true);
    }
}
