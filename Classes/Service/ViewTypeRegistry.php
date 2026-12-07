<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Service;

use Psr\EventDispatcher\EventDispatcherInterface;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\SingletonInterface;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use Webconsulting\RecordsListTypes\Event\RegisterViewModesEvent;
use Webconsulting\RecordsListTypes\Utility\AllowedViewModesUtility;
use Webconsulting\RecordsListTypes\Utility\ArrayUtility;

/**
 * ViewTypeRegistry - Manages view types from TSconfig for the records module.
 *
 * View types can be registered via TSconfig:
 *
 * mod.web_list.viewMode.types {
 *     myview {
 *         label = My Custom View
 *         icon = content-text
 *         description = Custom view for specific content
 *         template = MyView
 *         partial = MyCard
 *         css = EXT:my_ext/Resources/Public/Css/my-view.css
 *         js = @my-ext/my-view.js
 *         displayColumns = title,date,teaser
 *         columnsFromTCA = 1
 *     }
 * }
 *
 * Built-in view types (list, grid, compact, teaser) are always available.
 */
final class ViewTypeRegistry implements SingletonInterface
{
    /**
     * Built-in view types with their default configuration. Shared with
     * {@see ViewModeResolver}, which needs the same label, icon and
     * description for the view switcher.
     */
    public const array BUILTIN_TYPES = [
        'list' => [
            'label' => 'records_list_types.messages:viewMode.list',
            'icon' => 'actions-viewmode-list',
            'description' => 'records_list_types.messages:viewMode.list.description',
            'builtin' => true,
            'handler' => 'list', // Special handling - delegates to parent controller
        ],
        'grid' => [
            'label' => 'records_list_types.messages:viewMode.grid',
            'icon' => 'actions-viewmode-tiles',
            'description' => 'records_list_types.messages:viewMode.grid.description',
            'builtin' => true,
            'template' => 'GridView',
            'partial' => 'Card',
            'css' => 'EXT:records_list_types/Resources/Public/Css/grid-view.css',
            'columnsFromTCA' => true,
        ],
        'compact' => [
            'label' => 'records_list_types.messages:viewMode.compact',
            'icon' => 'actions-menu',
            'description' => 'records_list_types.messages:viewMode.compact.description',
            'builtin' => true,
            'template' => 'CompactView',
            'partial' => 'CompactRow',
            'css' => 'EXT:records_list_types/Resources/Public/Css/compact-view.css',
            'columnsFromTCA' => true,
        ],
        'teaser' => [
            'label' => 'records_list_types.messages:viewMode.teaser',
            'icon' => 'content-news',
            'description' => 'records_list_types.messages:viewMode.teaser.description',
            'builtin' => true,
            'template' => 'TeaserView',
            'partial' => 'TeaserCard',
            'css' => 'EXT:records_list_types/Resources/Public/Css/teaser-view.css',
            'displayColumns' => 'label,datetime,teaser', // Special column names resolved at runtime
            'columnsFromTCA' => false,
        ],
        'canvas' => [
            'label' => 'records_list_types.messages:viewMode.canvas',
            'icon' => 'actions-workflow',
            'description' => 'records_list_types.messages:viewMode.canvas.description',
            'builtin' => true,
            'template' => 'CanvasView',
            'partial' => 'CanvasCard',
            'css' => 'EXT:records_list_types/Resources/Public/Css/canvas-view.css',
            'js' => '@webconsulting/records-list-types/CanvasView.js',
            'displayColumns' => 'label,datetime,teaser',
            'columnsFromTCA' => false,
            'useCorePageTranslations' => true,
        ],
    ];

    /** Shared base CSS loaded for all view types. */
    private const string BASE_CSS = 'EXT:records_list_types/Resources/Public/Css/base.css';

    /**
     * Cached view types per page
     * @var array<int, array<string, array<string, mixed>>>
     */
    private array $cache = [];

    public function __construct(
        private readonly EventDispatcherInterface $eventDispatcher,
    ) {}

    /**
     * Get all registered view types for a page.
     *
     * @param int $pageId The page ID for TSconfig resolution
     * @return array<string, array<string, mixed>> Map of view type ID => configuration
     */
    public function getViewTypes(int $pageId): array
    {
        if (isset($this->cache[$pageId])) {
            return $this->cache[$pageId];
        }

        // Start with built-in types
        $types = self::BUILTIN_TYPES;

        // Allow extensions to register types via PSR-14 event
        $event = new RegisterViewModesEvent($types);
        $this->eventDispatcher->dispatch($event);
        $types = $event->getViewModes();

        // Merge TSconfig types
        $tsTypes = ArrayUtility::arrayPath(
            BackendUtility::getPagesTSconfig($pageId),
            ['mod.', 'web_list.', 'viewMode.', 'types.'],
        );

        foreach ($tsTypes as $typeId => $config) {
            $typeId = rtrim((string)$typeId, '.');
            if (!is_array($config)) {
                continue;
            }

            $typedConfig = ArrayUtility::stringKeyArray($config);

            // Merge with existing type or create new
            if (isset($types[$typeId])) {
                // Override only keys explicitly set in TSconfig so built-in
                // or event-registered defaults (stylesheet, icon, label,
                // builtin flag, etc.) survive single-key overrides such as
                // mod.web_list.viewMode.types.grid.itemsPerPage = 100.
                $types[$typeId] = array_merge($types[$typeId], $this->normalizeOverrides($typedConfig));
            } else {
                // New custom type
                $types[$typeId] = $this->normalizeConfig($typedConfig, $typeId);
            }
        }

        $this->cache[$pageId] = $types;
        return $types;
    }

    /**
     * Get configuration for a specific view type.
     *
     * @param string $typeId The view type identifier
     * @param int $pageId The page ID for TSconfig resolution
     * @return array<string, mixed>|null The type configuration or null if not found
     */
    public function getViewType(string $typeId, int $pageId): ?array
    {
        $types = $this->getViewTypes($pageId);
        return $types[$typeId] ?? null;
    }

    /**
     * Check if a view type exists.
     */
    public function hasViewType(string $typeId, int $pageId): bool
    {
        return $this->getViewType($typeId, $pageId) !== null;
    }

    /**
     * Get allowed view types for a page.
     *
     * @param int $pageId The page ID
     * @return array<string, array<string, mixed>> Filtered map of allowed view types
     */
    public function getAllowedViewTypes(int $pageId): array
    {
        $allTypes = $this->getViewTypes($pageId);

        $allowedIds = AllowedViewModesUtility::fromPageTsConfig(BackendUtility::getPagesTSconfig($pageId));
        if ($allowedIds === []) {
            $allowedIds = array_keys($allTypes);
        }

        return array_filter(
            $allTypes,
            fn(string $typeId): bool => in_array($typeId, $allowedIds, true),
            ARRAY_FILTER_USE_KEY,
        );
    }

    /**
     * Get the default view type for a page.
     */
    public function getDefaultViewType(int $pageId): string
    {
        $tsConfig = BackendUtility::getPagesTSconfig($pageId);
        $default = ArrayUtility::stringValue(
            ArrayUtility::valuePath($tsConfig, ['mod.', 'web_list.', 'viewMode.', 'default'])
                ?? ArrayUtility::valuePath($tsConfig, ['mod.', 'web_list.', 'gridView.', 'default']),
            'list',
        );

        // Validate it exists
        if (!$this->hasViewType($default, $pageId)) {
            return 'list';
        }

        return $default;
    }

    /**
     * Get template paths for a view type.
     *
     * @param string $typeId The view type identifier
     * @param int $pageId The page ID
     * @return array{template: string, partial: string, templateRootPaths: array<int, string>, partialRootPaths: array<int, string>, layoutRootPaths: array<int, string>}
     */
    public function getTemplatePaths(string $typeId, int $pageId): array
    {
        $config = $this->getViewType($typeId, $pageId);

        if ($config === null) {
            // Fallback to grid
            $config = self::BUILTIN_TYPES['grid'];
        }

        // Default paths
        $templatePaths = ['EXT:records_list_types/Resources/Private/Templates/'];
        $partialPaths = ['EXT:records_list_types/Resources/Private/Partials/'];
        $layoutPaths = ['EXT:records_list_types/Resources/Private/Layouts/'];

        // Add custom paths from TSconfig if specified. Fluid resolves paths
        // in reverse array order (last entry wins), so custom paths must be
        // APPENDED to take precedence — otherwise a custom view's partial
        // with the same name as a built-in one (e.g. TranslationStrip,
        // RecordActions) silently resolves to the built-in file.
        $templateRootPath = $config['templateRootPath'] ?? null;
        if (is_string($templateRootPath) && $templateRootPath !== '') {
            $templatePaths[] = $templateRootPath;
        }
        $partialRootPath = $config['partialRootPath'] ?? null;
        if (is_string($partialRootPath) && $partialRootPath !== '') {
            $partialPaths[] = $partialRootPath;
        }
        $layoutRootPath = $config['layoutRootPath'] ?? null;
        if (is_string($layoutRootPath) && $layoutRootPath !== '') {
            $layoutPaths[] = $layoutRootPath;
        }

        $templateName = $config['template'] ?? null;
        $partialName = $config['partial'] ?? null;

        return [
            'template' => is_string($templateName) ? $templateName : $this->getDefaultTemplateName($typeId),
            'partial' => is_string($partialName) ? $partialName : 'Card',
            'templateRootPaths' => $templatePaths,
            'partialRootPaths' => $partialPaths,
            'layoutRootPaths' => $layoutPaths,
        ];
    }

    /**
     * Get CSS files for a view type.
     *
     * Always includes base.css first, followed by the view-specific CSS.
     *
     * @return array<int, string>
     */
    public function getCssFiles(string $typeId, int $pageId): array
    {
        $config = $this->getViewType($typeId, $pageId);
        $cssRaw = $config['css'] ?? '';
        $css = is_scalar($cssRaw) ? (string)$cssRaw : '';

        return $css !== ''
            ? [self::BASE_CSS, $css]
            : [self::BASE_CSS];
    }

    /**
     * Get JS modules for a view type.
     *
     * @return array<int, string>
     */
    public function getJsModules(string $typeId, int $pageId): array
    {
        $config = $this->getViewType($typeId, $pageId);
        if ($config === null) {
            return ['@webconsulting/records-list-types/GridViewActions.js'];
        }

        $modules = ['@webconsulting/records-list-types/GridViewActions.js']; // Always include base
        $js = $config['js'] ?? null;
        if (!in_array($js, [null, '', []], true)) {
            $custom = is_array($js)
                ? array_map(static fn(mixed $v): string => is_scalar($v) ? (string)$v : '', $js)
                : (is_scalar($js) ? [(string)$js] : []);
            $modules = array_merge($modules, $custom);
        }

        return array_values(array_unique($modules));
    }

    /**
     * Get display columns configuration for a view type.
     *
     * @return array{columns: array<int, string>, fromTCA: bool}
     */
    public function getDisplayColumnsConfig(string $typeId, int $pageId): array
    {
        $config = $this->getViewType($typeId, $pageId);

        if ($config === null) {
            return ['columns' => [], 'fromTCA' => true];
        }

        $columns = [];
        $displayColumns = $config['displayColumns'] ?? null;
        if (!in_array($displayColumns, [null, '', []], true)) {
            if (is_array($displayColumns)) {
                $columns = array_values(array_filter(
                    array_map(static fn(mixed $v): string => is_scalar($v) ? (string)$v : '', $displayColumns),
                    static fn(string $column): bool => $column !== '',
                ));
            } else {
                $columns = GeneralUtility::trimExplode(',', is_scalar($displayColumns) ? (string)$displayColumns : '', true);
            }
        }

        $fromTCARaw = $config['columnsFromTCA'] ?? true;
        $fromTCA = in_array($fromTCARaw, [true, 1, '1'], true);

        return [
            'columns' => $columns,
            'fromTCA' => $fromTCA,
        ];
    }

    /**
     * Check if a view type is built-in (has special handling).
     */
    public function isBuiltinType(string $typeId): bool
    {
        return isset(self::BUILTIN_TYPES[$typeId]);
    }

    /**
     * Check if a view type should delegate to parent controller (list view).
     */
    public function shouldDelegateToParent(string $typeId, int $pageId): bool
    {
        $config = $this->getViewType($typeId, $pageId);
        return $config !== null && ($config['handler'] ?? '') === 'list';
    }

    /**
     * Check whether the page-translations block above the list should be
     * rendered by TYPO3 Core's renderer instead of the view type's template.
     */
    public function usesCorePageTranslations(string $typeId, int $pageId): bool
    {
        $config = $this->getViewType($typeId, $pageId);
        return $config !== null && in_array($config['useCorePageTranslations'] ?? false, [true, 1, '1'], true);
    }

    /**
     * Normalize TSconfig to internal format.
     *
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    private function normalizeConfig(array $config, string $typeId): array
    {
        return [
            'label' => $config['label'] ?? $typeId,
            'icon' => $config['icon'] ?? 'actions-viewmode-list',
            'description' => $config['description'] ?? '',
            'template' => $config['template'] ?? $this->getDefaultTemplateName($typeId),
            'partial' => $config['partial'] ?? 'Card',
            'css' => $config['css'] ?? null,
            'js' => $config['js'] ?? null,
            'templateRootPath' => $config['templateRootPath'] ?? null,
            'partialRootPath' => $config['partialRootPath'] ?? null,
            'layoutRootPath' => $config['layoutRootPath'] ?? null,
            'displayColumns' => $config['displayColumns'] ?? null,
            'columnsFromTCA' => isset($config['columnsFromTCA'])
                ? (in_array($config['columnsFromTCA'], [true, 1, '1'], true))
                : true,
            'useCorePageTranslations' => isset($config['useCorePageTranslations'])
                && in_array($config['useCorePageTranslations'], [true, 1, '1'], true),
            'builtin' => false,
        ];
    }

    /**
     * Normalize only keys explicitly present in TSconfig for an existing view type.
     *
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    private function normalizeOverrides(array $config): array
    {
        $overrides = [];
        foreach (['label', 'icon', 'description', 'template', 'partial', 'css', 'js', 'templateRootPath', 'partialRootPath', 'layoutRootPath', 'displayColumns'] as $key) {
            if (array_key_exists($key, $config)) {
                $overrides[$key] = $config[$key];
            }
        }
        if (array_key_exists('columnsFromTCA', $config)) {
            $overrides['columnsFromTCA'] = in_array($config['columnsFromTCA'], [true, 1, '1'], true);
        }
        if (array_key_exists('useCorePageTranslations', $config)) {
            $overrides['useCorePageTranslations'] = in_array($config['useCorePageTranslations'], [true, 1, '1'], true);
        }

        return $overrides;
    }

    /**
     * Get default template name for a type ID.
     */
    private function getDefaultTemplateName(string $typeId): string
    {
        // Convert type-id to TypeIdView format
        $parts = explode('_', str_replace('-', '_', $typeId));
        $name = implode('', array_map(ucfirst(...), $parts));
        return $name . 'View';
    }

    /**
     * Clear the cache (useful for testing).
     */
    public function clearCache(): void
    {
        $this->cache = [];
    }
}
