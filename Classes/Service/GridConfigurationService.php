<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Service;

use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Schema\TcaSchemaFactory;
use TYPO3\CMS\Core\SingletonInterface;
use Webconsulting\RecordsListTypes\Utility\AllowedViewModesUtility;
use Webconsulting\RecordsListTypes\Utility\ArrayUtility;

/**
 * GridConfigurationService - Resolves per-table field mappings from TSconfig.
 *
 * Parses and caches TSconfig configuration for the Grid View, providing
 * field mappings for card rendering (title, description, image fields).
 */
final class GridConfigurationService implements SingletonInterface
{
    /** Default number of columns in the grid. */
    private const int DEFAULT_COLS = 4;

    /** @var array<string, array{titleField: ?string, configuredTitleField: ?string, descriptionField: ?string, imageField: ?string, preview: bool, hiddenField: string}> Runtime cache for table configurations */
    private array $tableConfigCache = [];
    public function __construct(
        private readonly TcaSchemaFactory $tcaSchemaFactory,
    ) {}

    /**
     * Get the configuration for a specific table.
     *
     * @param string $table The database table name
     * @param int $pageId The page ID for TSconfig resolution
     * @return array{titleField: ?string, configuredTitleField: ?string, descriptionField: ?string, imageField: ?string, preview: bool, hiddenField: string}
     */
    public function getTableConfig(string $table, int $pageId): array
    {
        $cacheKey = $table . '_' . $pageId;

        if (isset($this->tableConfigCache[$cacheKey])) {
            return $this->tableConfigCache[$cacheKey];
        }

        $tableConfig = ArrayUtility::arrayPath(
            BackendUtility::getPagesTSconfig($pageId),
            ['mod.', 'web_list.', 'gridView.', 'table.', $table . '.'],
        );

        $hiddenField = $this->getHiddenFieldName($table);

        $configuredTitleFieldRaw = $tableConfig['titleField'] ?? null;
        $configuredTitleField = is_string($configuredTitleFieldRaw) && trim($configuredTitleFieldRaw) !== ''
            ? trim($configuredTitleFieldRaw)
            : null;
        $descriptionFieldRaw = $tableConfig['descriptionField'] ?? null;
        $imageFieldRaw = $tableConfig['imageField'] ?? null;
        $previewRaw = $tableConfig['preview'] ?? '1';
        $preview = (is_string($previewRaw) || is_int($previewRaw) || is_bool($previewRaw))
            ? $this->parseBoolean($previewRaw)
            : true;

        $config = [
            'titleField' => $this->getTitleField($table, $tableConfig),
            'configuredTitleField' => $configuredTitleField,
            'descriptionField' => is_string($descriptionFieldRaw) ? $descriptionFieldRaw : null,
            'imageField' => is_string($imageFieldRaw) ? $imageFieldRaw : null,
            'preview' => $preview,
            'hiddenField' => $hiddenField,
        ];

        $this->tableConfigCache[$cacheKey] = $config;

        return $config;
    }

    /**
     * Get the global grid configuration (not table-specific).
     *
     * @param int $pageId The page ID for TSconfig resolution
     * @return array{cols: int, default: string, allowedViews: string[]}
     */
    public function getGlobalConfig(int $pageId): array
    {
        $tsConfig = BackendUtility::getPagesTSconfig($pageId);
        $gridViewConfig = ArrayUtility::arrayPath($tsConfig, ['mod.', 'web_list.', 'gridView.']);

        $allowedViews = AllowedViewModesUtility::fromPageTsConfig($tsConfig);
        if ($allowedViews === []) {
            $allowedViews = ['list', 'grid'];
        }

        return [
            'cols' => $this->validateCols(ArrayUtility::intValue($gridViewConfig['cols'] ?? null, self::DEFAULT_COLS)),
            'default' => ArrayUtility::stringValue($gridViewConfig['default'] ?? null, 'list'),
            'allowedViews' => $allowedViews,
        ];
    }

    /**
     * Get the number of columns for the grid layout.
     *
     * @param int $pageId The page ID for TSconfig resolution
     * @return int Number of columns (2-6)
     */
    public function getColumnCount(int $pageId): int
    {
        return $this->getGlobalConfig($pageId)['cols'];
    }

    /**
     * Determine the title field for a table.
     *
     * Falls back to the TCA label field if not configured.
     *
     * @param string $table The database table name
     * @param array<string, mixed> $tableConfig The table-specific TSconfig
     * @return string The field name to use for the card title
     */
    private function getTitleField(string $table, array $tableConfig): string
    {
        // Use configured title field if available
        $titleField = $tableConfig['titleField'] ?? '';
        if (is_string($titleField) && $titleField !== '') {
            return $titleField;
        }

        // Fall back to the schema's configured label field
        if ($this->tcaSchemaFactory->has($table)) {
            $schemaConfig = $this->tcaSchemaFactory->get($table)->getRawConfiguration();
            $labelField = $schemaConfig['label'] ?? null;
            if (is_string($labelField) && $labelField !== '') {
                return $labelField;
            }
        }

        // Ultimate fallback
        return 'uid';
    }

    /**
     * Validate and normalize the column count.
     *
     * @param int $cols The configured column count
     * @return int A valid column count between 2 and 6
     */
    private function validateCols(int $cols): int
    {
        if ($cols < 2) {
            return 2;
        }
        if ($cols > 6) {
            return 6;
        }
        return $cols;
    }

    /**
     * Parse a string value as boolean.
     *
     * @param string|int|bool $value The value to parse
     * @return bool The boolean result
     */
    private function parseBoolean(string|int|bool $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value)) {
            return $value !== 0;
        }
        return !in_array(strtolower($value), ['0', 'false', 'no', ''], true);
    }

    /**
     * Check if a table has an image field configured.
     *
     * @param string $table The database table name
     * @param int $pageId The page ID for TSconfig resolution
     * @return bool True if an image field is configured
     */
    public function hasImageField(string $table, int $pageId): bool
    {
        $config = $this->getTableConfig($table, $pageId);
        return $config['imageField'] !== null && $config['imageField'] !== '';
    }

    /**
     * Check if thumbnails/previews are enabled for a table.
     *
     * @param string $table The database table name
     * @param int $pageId The page ID for TSconfig resolution
     * @return bool True if previews are enabled
     */
    public function isPreviewEnabled(string $table, int $pageId): bool
    {
        $config = $this->getTableConfig($table, $pageId);
        return $config['preview'] === true;
    }

    /**
     * Clear the runtime cache.
     *
     * Useful in testing or when TSconfig changes dynamically.
     */
    public function clearCache(): void
    {
        $this->tableConfigCache = [];
    }

    private function getHiddenFieldName(string $table): string
    {
        if (!$this->tcaSchemaFactory->has($table)) {
            return 'hidden';
        }

        $schemaConfig = $this->tcaSchemaFactory->get($table)->getRawConfiguration();
        $enableColumns = is_array($schemaConfig['enablecolumns'] ?? null) ? $schemaConfig['enablecolumns'] : [];
        $disabledField = $enableColumns['disabled'] ?? null;
        if (is_string($disabledField) && $disabledField !== '') {
            return $disabledField;
        }

        return 'hidden';
    }

    /**
     * Get all configured tables from TSconfig.
     *
     * @param int $pageId The page ID for TSconfig resolution
     * @return string[] List of table names with explicit Grid View configuration
     */
    public function getConfiguredTables(int $pageId): array
    {
        $tableConfigs = ArrayUtility::arrayPath(
            BackendUtility::getPagesTSconfig($pageId),
            ['mod.', 'web_list.', 'gridView.', 'table.'],
        );

        $tables = [];
        foreach (array_keys($tableConfigs) as $key) {
            // TSconfig array keys have trailing dots
            $tableName = rtrim((string)$key, '.');
            if ($tableName !== '') {
                $tables[] = $tableName;
            }
        }

        return $tables;
    }
}
