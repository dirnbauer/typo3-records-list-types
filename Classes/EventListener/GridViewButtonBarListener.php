<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\EventListener;

use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Backend\Context\PageContext;
use TYPO3\CMS\Backend\Module\ModuleInterface;
use TYPO3\CMS\Backend\Routing\Route;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Backend\Template\Components\ButtonBar;
use TYPO3\CMS\Backend\Template\Components\Buttons\DropDownButton;
use TYPO3\CMS\Backend\Template\Components\ComponentFactory;
use TYPO3\CMS\Backend\Template\Components\ModifyButtonBarEvent;
use TYPO3\CMS\Core\Attribute\AsEventListener;
use TYPO3\CMS\Core\Imaging\IconFactory;
use TYPO3\CMS\Core\Imaging\IconSize;
use TYPO3\CMS\Core\Localization\LanguageService;
use TYPO3\CMS\Core\Page\PageRenderer;
use Webconsulting\RecordsListTypes\Constants;
use Webconsulting\RecordsListTypes\Service\PageAccessResolver;
use Webconsulting\RecordsListTypes\Service\RecordListRequestParameterService;
use Webconsulting\RecordsListTypes\Service\ViewModeResolver;
use Webconsulting\RecordsListTypes\Utility\ArrayUtility;

/**
 * GridViewButtonBarListener - Injects view mode toggle buttons into the DocHeader.
 *
 * Adds a dropdown for switching between view modes (list, grid, compact, teaser,
 * and any custom types) when multiple modes are available, or nothing if only
 * one mode is allowed.
 */
#[AsEventListener(event: ModifyButtonBarEvent::class)]
final readonly class GridViewButtonBarListener
{
    public function __construct(
        private ViewModeResolver $viewModeResolver,
        private IconFactory $iconFactory,
        private UriBuilder $uriBuilder,
        private PageRenderer $pageRenderer,
        private ComponentFactory $componentFactory,
        private RecordListRequestParameterService $requestParameterService,
        private PageAccessResolver $pageAccessResolver,
    ) {}

    public function __invoke(ModifyButtonBarEvent $event): void
    {
        $request = $event->getRequest();

        // Only act on the Records module
        if (!$this->isRecordsModule($request)) {
            return;
        }

        $rawPageId = $this->getPageIdFromRequest($request);
        if ($rawPageId > 0) {
            $resolvedPageId = $this->pageAccessResolver->resolveAccessibleLivePageId($rawPageId);
            if ($resolvedPageId === null) {
                return;
            }
            $pageId = $resolvedPageId;
        } else {
            $pageId = 0;
        }
        $tableName = $this->getTableNameFromRequest($request);

        // Always load CSS for button styling
        $this->pageRenderer->addCssFile('EXT:records_list_types/Resources/Public/Css/view-mode-toggle.css');

        // Check if toggle should be shown (requires at least 2 allowed modes)
        if (!$this->viewModeResolver->shouldShowToggle($pageId)) {
            return;
        }

        // Get current and allowed modes
        $currentMode = $this->viewModeResolver->getActiveViewMode($request, $pageId, $tableName);
        $viewModes = $this->viewModeResolver->getViewModesForDisplay($pageId);

        // Filter to only allowed modes
        $allowedModes = array_filter($viewModes, fn(array $config) => $config['allowed']);

        // Need at least 2 modes to show a toggle
        if (count($allowedModes) < 2) {
            return;
        }

        $buttons = $event->getButtons();

        // Create dropdown button with view mode options
        $dropdownButton = $this->createViewModeDropdown(
            $allowedModes,
            $currentMode,
            $request,
            $pageId,
        );

        $buttons[ButtonBar::BUTTON_POSITION_RIGHT][5][] = $dropdownButton;

        $event->setButtons($buttons);
    }

    /**
     * Create a dropdown button with view mode options.
     *
     * @param array<string, array{id: string, label: string, icon: string, description: string, allowed: bool}> $allowedModes
     */
    private function createViewModeDropdown(
        array $allowedModes,
        string $currentMode,
        ServerRequestInterface $request,
        int $pageId,
    ): DropDownButton {
        $queryParams = $request->getQueryParams();
        $lang = $this->getLanguageService();

        // Get current mode config for the dropdown label
        $currentModeConfig = $allowedModes[$currentMode] ?? null;
        if ($currentModeConfig === null) {
            $currentModeConfig = reset($allowedModes);
        }
        if ($currentModeConfig === false) {
            return $this->componentFactory->createDropDownButton();
        }

        // Create dropdown button showing the active view mode label
        $dropdownButton = $this->componentFactory->createDropDownButton()
            ->setLabel($lang->sL('records_list_types.messages:button.viewMode'))
            ->setIcon($this->iconFactory->getIcon($currentModeConfig['icon'], IconSize::SMALL))
            ->setShowLabelText(true)
            ->setShowActiveLabelText(true);

        // Add radio items for each view mode
        $preservedParams = $this->requestParameterService->getPreservedListParameters($request);
        $listModeParams = $this->buildListModeParameters($preservedParams);
        foreach ($allowedModes as $modeId => $modeConfig) {
            $routeParams = [
                'id' => $pageId,
                'displayMode' => $modeId,
            ];

            $routeParams = array_replace(
                $routeParams,
                $modeId === Constants::DEFAULT_VIEW_MODE ? $listModeParams : $preservedParams,
            );

            try {
                $url = (string)$this->uriBuilder->buildUriFromRoute(Constants::MODULE_ROUTE, $routeParams);
            } catch (\Exception) {
                $params = $queryParams;
                if ($modeId === Constants::DEFAULT_VIEW_MODE) {
                    unset($params['pointer'], $params['sort'], $params['sortingMode']);
                }
                $params['displayMode'] = $modeId;
                $url = (string)$request->getUri()->withQuery(http_build_query($params));
            }

            $dropdownItem = $this->componentFactory->createDropDownRadio()
                ->setActive($currentMode === $modeId)
                ->setLabel($modeConfig['label'])
                ->setTitle($lang->sL($modeConfig['description']))
                ->setHref($url)
                ->setIcon($this->iconFactory->getIcon($modeConfig['icon'], IconSize::SMALL));

            $dropdownButton->addItem($dropdownItem);
        }

        return $dropdownButton;
    }

    /**
     * Core's classic List view expects scalar pagination and sorting parameters
     * (`pointer`, `sortField`, `sortRev`) instead of the per-table array
     * parameters (`pointer[table]`, `sort[table][field]`, `sortingMode[table]`)
     * used by alternative views. Strip those array parameters so switching back
     * to List view via the DocHeader dropdown never forwards malformed arrays.
     *
     * @param array<string, mixed> $preservedParams
     * @return array<string, mixed>
     */
    private function buildListModeParameters(array $preservedParams): array
    {
        if (is_array($preservedParams['pointer'] ?? null)) {
            unset($preservedParams['pointer']);
        }
        unset($preservedParams['sort'], $preservedParams['sortingMode']);

        return $preservedParams;
    }

    /**
     * Get the language service.
     */
    private function getLanguageService(): LanguageService
    {
        $lang = $GLOBALS['LANG'] ?? null;
        if (!$lang instanceof LanguageService) {
            throw new \RuntimeException('LanguageService not available', 1735600100);
        }
        return $lang;
    }

    /**
     * Check if the current request is for the Records module.
     */
    private function isRecordsModule(ServerRequestInterface $request): bool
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
            $routeIdentifier = is_string($routeIdentifier) ? $routeIdentifier : '';
            foreach (Constants::MODULE_IDENTIFIERS as $identifier) {
                if (str_starts_with($routeIdentifier, $identifier)) {
                    return true;
                }
            }
        }

        $module = $request->getAttribute('module');
        if ($module instanceof ModuleInterface) {
            $moduleIdentifier = $module->getIdentifier();
            if (in_array($moduleIdentifier, Constants::MODULE_IDENTIFIERS, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get the page ID from the request.
     */
    private function getPageIdFromRequest(ServerRequestInterface $request): int
    {
        $pageContext = $request->getAttribute('pageContext');
        if ($pageContext instanceof PageContext) {
            return $pageContext->pageId;
        }

        $idParam = ArrayUtility::mergedRequestParameters($request)['id'] ?? null;
        if ($idParam !== null) {
            return is_numeric($idParam) ? (int)$idParam : 0;
        }

        $routeParams = $request->getAttribute('routing');
        if (is_array($routeParams) && isset($routeParams['id'])) {
            $idValue = $routeParams['id'];
            return is_numeric($idValue) ? (int)$idValue : 0;
        }

        return 0;
    }

    private function getTableNameFromRequest(ServerRequestInterface $request): string
    {
        $table = ArrayUtility::mergedRequestParameters($request)['table'] ?? null;

        return is_string($table) ? $table : '';
    }
}
