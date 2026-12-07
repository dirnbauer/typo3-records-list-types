<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Service;

use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Backend\Module\ModuleData;
use TYPO3\CMS\Backend\Module\ModuleInterface;
use TYPO3\CMS\Backend\Routing\Route;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Utility\MathUtility;
use Webconsulting\RecordsListTypes\Constants;
use Webconsulting\RecordsListTypes\Utility\ArrayUtility;

/**
 * Reads and validates record-list filter state from request parameters and module data.
 */
final readonly class RecordFilterStateService
{
    public const string SHOW_PARAMETER = 'filters';
    public const string VALUES_PARAMETER = 'recordFilters';

    public function shouldShow(ServerRequestInterface $request): bool
    {
        $params = $this->getMergedParameters($request);

        if (array_key_exists(self::SHOW_PARAMETER, $params)) {
            return $this->isTruthy($params[self::SHOW_PARAMETER] ?? null);
        }

        if (isset($params[self::VALUES_PARAMETER]) && is_array($params[self::VALUES_PARAMETER])) {
            return true;
        }

        $moduleData = $request->getAttribute('moduleData');
        if ($moduleData instanceof ModuleData) {
            return $this->isTruthy($moduleData->get(self::SHOW_PARAMETER, false));
        }

        return false;
    }

    public function persistVisibilityPreferenceFromRequest(ServerRequestInterface $request): void
    {
        $params = $this->getMergedParameters($request);
        if (!array_key_exists(self::SHOW_PARAMETER, $params)) {
            return;
        }

        $moduleData = $request->getAttribute('moduleData');
        if (!$moduleData instanceof ModuleData) {
            return;
        }

        $moduleData->set(self::SHOW_PARAMETER, $this->isTruthy($params[self::SHOW_PARAMETER] ?? null));

        $backendUser = $this->getBackendUser();
        if ($backendUser instanceof BackendUserAuthentication) {
            $backendUser->pushModuleData($moduleData->getModuleIdentifier(), $moduleData->toArray());
        }
    }

    public function getSelectedTable(ServerRequestInterface $request): string
    {
        $params = $this->getMergedParameters($request);
        $table = $params['table'] ?? null;
        return is_scalar($table) ? trim((string)$table) : '';
    }

    /**
     * @return array<string, mixed>
     */
    public function getActiveValuesForTable(ServerRequestInterface $request, string $table): array
    {
        $params = $this->getMergedParameters($request);
        $allValues = $params[self::VALUES_PARAMETER] ?? [];
        if (!is_array($allValues)) {
            return [];
        }

        $tableValues = $allValues[$table] ?? [];
        return is_array($tableValues) ? ArrayUtility::stringKeyArray($tableValues) : [];
    }

    public function hasActiveValuesForTable(ServerRequestInterface $request, string $table): bool
    {
        foreach ($this->getActiveValuesForTable($request, $table) as $value) {
            if (is_scalar($value) && trim((string)$value) !== '') {
                return true;
            }
            if (!is_array($value)) {
                continue;
            }
            foreach ($value as $nestedValue) {
                if (is_scalar($nestedValue) && trim((string)$nestedValue) !== '') {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Validates submitted values against the table's configured filters.
     * Unknown filter ids, invalid values and disallowed category uids are ignored.
     *
     * @param array<int, array<string, mixed>> $filters
     * @param array<string, mixed> $submittedValues
     * @return array<string, mixed>
     */
    public function extractValidatedValues(array $filters, array $submittedValues): array
    {
        $validated = [];
        foreach ($filters as $filter) {
            $id = is_string($filter['id'] ?? null) ? $filter['id'] : '';
            if ($id === '' || !array_key_exists($id, $submittedValues)) {
                continue;
            }
            $value = $this->validateFilterValue($filter, $submittedValues[$id]);
            if ($value !== null) {
                $validated[$id] = $value;
            }
        }

        return $validated;
    }

    /**
     * @return list<int>
     */
    public function parseCategoryUids(mixed $value): array
    {
        if (!is_scalar($value)) {
            return [];
        }

        $uids = [];
        foreach (explode(',', (string)$value) as $part) {
            $trimmed = trim($part);
            if ($trimmed === '' || !MathUtility::canBeInterpretedAsInteger($trimmed)) {
                continue;
            }
            $uid = (int)$trimmed;
            if ($uid > 0) {
                $uids[] = $uid;
            }
        }

        return array_values(array_unique($uids));
    }

    public function isValidIsoDate(string $value): bool
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return false;
        }
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $parsed instanceof \DateTimeImmutable && $parsed->format('Y-m-d') === $value;
    }

    public function isRecordsModuleRequest(ServerRequestInterface $request): bool
    {
        $route = $request->getAttribute('route');
        if ($route instanceof Route) {
            $routePath = $route->getPath();
            if (str_contains($routePath, '/module/content/records')
                || str_contains($routePath, '/module/web/list')) {
                return true;
            }
            $moduleName = $route->getOption('moduleName');
            if (is_string($moduleName) && in_array($moduleName, Constants::MODULE_IDENTIFIERS, true)) {
                return true;
            }
            $routeIdentifier = $route->getOption('_identifier');
            if (is_string($routeIdentifier) && in_array($routeIdentifier, Constants::MODULE_IDENTIFIERS, true)) {
                return true;
            }
        }

        $module = $request->getAttribute('module');
        return $module instanceof ModuleInterface
            && in_array($module->getIdentifier(), Constants::MODULE_IDENTIFIERS, true);
    }

    /**
     * @param array<int, array<string, mixed>> $filters
     * @return array<int, array<string, mixed>>
     */
    public function attachValues(array $filters, ServerRequestInterface $request, string $table): array
    {
        $values = $this->getActiveValuesForTable($request, $table);

        foreach ($filters as &$filter) {
            $id = is_string($filter['id'] ?? null) ? $filter['id'] : '';
            $value = $values[$id] ?? null;
            $filter['value'] = is_scalar($value) ? (string)$value : '';
            if (is_array($value)) {
                $from = $value['from'] ?? '';
                $to = $value['to'] ?? '';
                $filter['fromValue'] = is_scalar($from) ? (string)$from : '';
                $filter['toValue'] = is_scalar($to) ? (string)$to : '';
            } else {
                $filter['fromValue'] = '';
                $filter['toValue'] = '';
            }
            $options = is_array($filter['options'] ?? null) ? $this->normalizeOptions($filter['options']) : [];
            if ($options !== []) {
                $filter['selectedOption'] = $this->findSelectedOption($options, $filter['value']);
                if (is_scalar($filter['selectedOption']['value'] ?? null)) {
                    $filter['value'] = (string)$filter['selectedOption']['value'];
                }
            }
        }
        unset($filter);

        return $filters;
    }

    /**
     * @param array<string, mixed> $filter
     */
    private function validateFilterValue(array $filter, mixed $rawValue): mixed
    {
        $type = is_string($filter['type'] ?? null) ? $filter['type'] : '';

        return match ($type) {
            'text' => is_scalar($rawValue) && trim((string)$rawValue) !== '' ? trim((string)$rawValue) : null,
            'boolean' => is_scalar($rawValue) && in_array((string)$rawValue, ['0', '1'], true) ? (string)$rawValue : null,
            'select' => $this->validateSelectValue($filter, $rawValue),
            'dateRange' => $this->validateDateRangeValue($rawValue),
            'category' => $this->validateCategoryValue($filter, $rawValue),
            default => null,
        };
    }

    /**
     * @param array<string, mixed> $filter
     */
    private function validateSelectValue(array $filter, mixed $rawValue): ?string
    {
        if (!is_scalar($rawValue)) {
            return null;
        }
        $stringValue = (string)$rawValue;
        if ($stringValue === '') {
            return null;
        }
        $options = is_array($filter['options'] ?? null) ? $filter['options'] : [];
        foreach ($options as $option) {
            if (!is_array($option)) {
                continue;
            }
            $optionValue = $option['value'] ?? null;
            if (is_scalar($optionValue) && (string)$optionValue === $stringValue) {
                return $stringValue;
            }
        }

        return null;
    }

    /**
     * @return array{from: string, to: string}|null
     */
    private function validateDateRangeValue(mixed $rawValue): ?array
    {
        if (!is_array($rawValue)) {
            return null;
        }
        $fromRaw = is_scalar($rawValue['from'] ?? null) ? trim((string)$rawValue['from']) : '';
        $toRaw = is_scalar($rawValue['to'] ?? null) ? trim((string)$rawValue['to']) : '';
        $from = $this->isValidIsoDate($fromRaw) ? $fromRaw : '';
        $to = $this->isValidIsoDate($toRaw) ? $toRaw : '';
        if ($from === '' && $to === '') {
            return null;
        }

        return ['from' => $from, 'to' => $to];
    }

    /**
     * Resolves submitted category uids against the options offered to the
     * current user (respecting category mounts, page access and workspace),
     * accepting single uids as well as comma-separated uid lists.
     *
     * @param array<string, mixed> $filter
     */
    private function validateCategoryValue(array $filter, mixed $rawValue): ?string
    {
        $submittedUids = $this->parseCategoryUids($rawValue);
        if ($submittedUids === []) {
            return null;
        }

        $options = is_array($filter['options'] ?? null) ? $filter['options'] : [];
        $permittedUids = [];
        foreach ($options as $option) {
            if (!is_array($option)) {
                continue;
            }
            $optionValue = $option['value'] ?? null;
            if (!is_scalar($optionValue) || (string)$optionValue === '') {
                continue;
            }
            foreach ($this->parseCategoryUids((string)$optionValue) as $permittedUid) {
                $permittedUids[$permittedUid] = true;
            }
        }

        $allowed = array_values(array_filter(
            $submittedUids,
            static fn(int $uid): bool => isset($permittedUids[$uid]),
        ));

        return $allowed === [] ? null : implode(',', $allowed);
    }

    /**
     * @param array<mixed, mixed> $options
     * @return array<int, array<string, mixed>>
     */
    private function normalizeOptions(array $options): array
    {
        $normalized = [];
        foreach ($options as $option) {
            if (is_array($option)) {
                $normalized[] = ArrayUtility::stringKeyArray($option);
            }
        }

        return $normalized;
    }

    /**
     * @param array<int, array<string, mixed>> $options
     * @return array<string, mixed>
     */
    private function findSelectedOption(array $options, string $value): array
    {
        $fallback = [];
        foreach ($options as $option) {
            if (!is_array($option)) {
                continue;
            }
            $optionValue = $option['value'] ?? null;
            if ($optionValue === '') {
                $fallback = $option;
            }
            if (is_scalar($optionValue) && (string)$optionValue === $value) {
                return $option;
            }
            if (is_scalar($optionValue) && $this->optionValueContainsUid((string)$optionValue, $value)) {
                return $option;
            }
        }

        return $fallback;
    }

    private function optionValueContainsUid(string $optionValue, string $value): bool
    {
        if (!MathUtility::canBeInterpretedAsInteger($value)) {
            return false;
        }

        return in_array((string)(int)$value, explode(',', $optionValue), true);
    }

    private function isTruthy(mixed $value): bool
    {
        if (!is_scalar($value)) {
            return false;
        }

        return !in_array((string)$value, ['0', 'false', 'off', ''], true);
    }

    private function getBackendUser(): ?BackendUserAuthentication
    {
        $user = $GLOBALS['BE_USER'] ?? null;
        return $user instanceof BackendUserAuthentication ? $user : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function getMergedParameters(ServerRequestInterface $request): array
    {
        return ArrayUtility::mergedRequestParameters($request);
    }
}
