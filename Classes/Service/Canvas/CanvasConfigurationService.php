<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Service\Canvas;

use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\SingletonInterface;
use Webconsulting\RecordsListTypes\Utility\ArrayUtility;

/**
 * Resolves Canvas view settings from Page TSconfig (`mod.web_list.canvasView`).
 */
final readonly class CanvasConfigurationService implements SingletonInterface
{
    public const string RELATIONS_OFF = 'off';
    public const string RELATIONS_SELECTED = 'selected';
    public const string RELATIONS_ALL = 'all';

    /** @var list<string> */
    public const array ALLOWED_RELATIONS_MODES = [
        self::RELATIONS_OFF,
        self::RELATIONS_SELECTED,
        self::RELATIONS_ALL,
    ];

    /**
     * @return array{relationsMode: string, persistLayout: bool, disableSingleTableView: bool}
     */
    public function getConfig(int $pageId): array
    {
        return $this->resolveFromPageTsConfig(BackendUtility::getPagesTSconfig($pageId));
    }

    /**
     * @param array<mixed, mixed> $tsConfig Full Page TSconfig array
     * @return array{relationsMode: string, persistLayout: bool, disableSingleTableView: bool}
     */
    public function resolveFromPageTsConfig(array $tsConfig): array
    {
        $canvasConfig = ArrayUtility::arrayPath($tsConfig, ['mod.', 'web_list.', 'canvasView.']);

        $rawRelations = strtolower(trim(ArrayUtility::stringValue($canvasConfig['relations'] ?? null)));
        $relationsMode = in_array($rawRelations, self::ALLOWED_RELATIONS_MODES, true)
            ? $rawRelations
            : self::RELATIONS_SELECTED;

        $persistLayout = array_key_exists('persistLayout', $canvasConfig)
            ? $this->parseBoolean($canvasConfig['persistLayout'], true)
            : true;

        $disableSingleTableViewRaw = ArrayUtility::valuePath($tsConfig, ['mod.', 'web_list.', 'disableSingleTableView']);
        $disableSingleTableView = $this->parseBoolean($disableSingleTableViewRaw, false);

        return [
            'relationsMode' => $relationsMode,
            'persistLayout' => $persistLayout,
            'disableSingleTableView' => $disableSingleTableView,
        ];
    }

    public function getRelationsMode(int $pageId): string
    {
        return $this->getConfig($pageId)['relationsMode'];
    }

    public function isPersistLayoutEnabled(int $pageId): bool
    {
        return $this->getConfig($pageId)['persistLayout'];
    }

    public function isSingleTableViewDisabled(int $pageId): bool
    {
        return $this->getConfig($pageId)['disableSingleTableView'];
    }

    private function parseBoolean(mixed $value, bool $default): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value)) {
            return $value !== 0;
        }
        if (is_string($value)) {
            $normalized = strtolower(trim($value));
            if ($normalized === '') {
                return false;
            }

            return !in_array($normalized, ['0', 'false', 'no', 'off'], true);
        }

        return $default;
    }
}
