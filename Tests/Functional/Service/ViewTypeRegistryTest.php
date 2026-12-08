<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Tests\Functional\Service;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;
use Webconsulting\RecordsListTypes\Service\ViewTypeRegistry;

/**
 * Functional tests for ViewTypeRegistry: built-in & custom TSconfig types,
 * assets, templates, display columns, allowed lists, and partial overrides.
 */
final class ViewTypeRegistryTest extends FunctionalTestCase
{
    protected array $testExtensionsToLoad = [
        'webconsulting/records-list-types',
    ];

    private ViewTypeRegistry $subject;

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/Pages.csv');
        $this->subject = $this->get(ViewTypeRegistry::class);
    }

    #[Test]
    public function registryResolvesBuiltinAndCustomTypesDefaultsAllowedListAndCache(): void
    {
        $types = $this->subject->getViewTypes(1);
        foreach (['list', 'grid', 'compact', 'teaser', 'canvas'] as $builtin) {
            self::assertArrayHasKey($builtin, $types);
            self::assertTrue($this->subject->hasViewType($builtin, 1));
            self::assertTrue($this->subject->isBuiltinType($builtin));
        }

        // Custom 'kanban' type defined on page 5 via TSconfig.
        $page5Types = $this->subject->getViewTypes(5);
        self::assertArrayHasKey('kanban', $page5Types);
        self::assertSame('Kanban', $page5Types['kanban']['label']);
        self::assertSame('content-text', $page5Types['kanban']['icon']);
        self::assertTrue($this->subject->hasViewType('kanban', 5));
        self::assertFalse($this->subject->isBuiltinType('kanban'));

        // Missing/unknown types.
        self::assertNull($this->subject->getViewType('nonexistent', 1));
        self::assertFalse($this->subject->hasViewType('nonexistent', 1));
        self::assertFalse($this->subject->isBuiltinType('nonexistent'));

        $gridConfig = $this->subject->getViewType('grid', 1);
        self::assertNotNull($gridConfig);
        self::assertArrayHasKey('label', $gridConfig);
        self::assertArrayHasKey('icon', $gridConfig);

        // Delegation and defaults.
        self::assertTrue($this->subject->shouldDelegateToParent('list', 1));
        self::assertFalse($this->subject->shouldDelegateToParent('grid', 1));
        self::assertSame('list', $this->subject->getDefaultViewType(1));
        self::assertSame('grid', $this->subject->getDefaultViewType(2));

        // Allowed view types: page 1 inherits default (canvas is opt-in); page 2 restricts to list,grid,compact.
        $allowedPage1 = $this->subject->getAllowedViewTypes(1);
        self::assertArrayHasKey('list', $allowedPage1);
        self::assertArrayHasKey('grid', $allowedPage1);
        self::assertArrayHasKey('compact', $allowedPage1);
        self::assertArrayHasKey('teaser', $allowedPage1);
        self::assertArrayNotHasKey('canvas', $allowedPage1);

        $allowedPage2 = $this->subject->getAllowedViewTypes(2);
        self::assertArrayHasKey('list', $allowedPage2);
        self::assertArrayHasKey('grid', $allowedPage2);
        self::assertArrayHasKey('compact', $allowedPage2);
        self::assertArrayNotHasKey('teaser', $allowedPage2);

        // Cache reload preserves identical keys.
        $this->subject->clearCache();
        self::assertSame(array_keys($types), array_keys($this->subject->getViewTypes(1)));
    }

    #[Test]
    public function templatePathsAssetsDisplayColumnsAndCanvasDefaultsAreResolvedPerViewType(): void
    {
        // Template & partial paths.
        $gridPaths = $this->subject->getTemplatePaths('grid', 1);
        self::assertArrayHasKey('templateRootPaths', $gridPaths);
        self::assertArrayHasKey('partialRootPaths', $gridPaths);
        self::assertArrayHasKey('layoutRootPaths', $gridPaths);
        self::assertSame('GridView', $gridPaths['template']);
        self::assertSame('Card', $gridPaths['partial']);
        self::assertSame('CompactView', $this->subject->getTemplatePaths('compact', 1)['template']);
        self::assertSame('CompactRow', $this->subject->getTemplatePaths('compact', 1)['partial']);
        self::assertSame('TeaserView', $this->subject->getTemplatePaths('teaser', 1)['template']);
        self::assertSame('TeaserCard', $this->subject->getTemplatePaths('teaser', 1)['partial']);
        self::assertSame('GridView', $this->subject->getTemplatePaths('nonexistent', 1)['template']);
        self::assertSame('KanbanView', $this->subject->getTemplatePaths('kanban', 5)['template']);
        self::assertSame('KanbanCard', $this->subject->getTemplatePaths('kanban', 5)['partial']);

        // CSS files: base.css first, view-specific second, list/unknown only base.css, custom kanban.css.
        foreach (['grid' => 'grid-view.css', 'compact' => 'compact-view.css', 'teaser' => 'teaser-view.css'] as $type => $viewCss) {
            $files = $this->subject->getCssFiles($type, 1);
            self::assertCount(2, $files);
            self::assertStringContainsString('base.css', $files[0]);
            self::assertStringContainsString($viewCss, $files[1]);
        }
        foreach (['list', 'nonexistent'] as $baseOnlyType) {
            $files = $this->subject->getCssFiles($baseOnlyType, 1);
            self::assertCount(1, $files);
            self::assertStringContainsString('base.css', $files[0]);
        }
        $kanbanCss = $this->subject->getCssFiles('kanban', 5);
        self::assertCount(2, $kanbanCss);
        self::assertStringContainsString('base.css', $kanbanCss[0]);
        self::assertStringContainsString('kanban.css', $kanbanCss[1]);

        // JS modules always include base GridViewActions.js.
        foreach (['grid', 'compact', 'teaser', 'nonexistent'] as $type) {
            self::assertContains('@webconsulting/records-list-types/GridViewActions.js', $this->subject->getJsModules($type, 1));
        }

        // Display columns config.
        $gridCols = $this->subject->getDisplayColumnsConfig('grid', 1);
        self::assertTrue($gridCols['fromTCA']);
        $teaserCols = $this->subject->getDisplayColumnsConfig('teaser', 1);
        self::assertFalse($teaserCols['fromTCA']);
        self::assertNotEmpty($teaserCols['columns']);
        $kanbanCols = $this->subject->getDisplayColumnsConfig('kanban', 5);
        self::assertFalse($kanbanCols['fromTCA']);
        self::assertContains('title', $kanbanCols['columns']);
        self::assertContains('status', $kanbanCols['columns']);

        // Canvas built-in defaults and core page translations flag.
        $canvas = $this->subject->getViewType('canvas', 1);
        self::assertNotNull($canvas);
        self::assertSame('records_list_types.messages:viewMode.canvas', $canvas['label']);
        self::assertSame('records_list_types.messages:viewMode.canvas.description', $canvas['description']);
        self::assertSame('actions-workflow', $canvas['icon']);
        self::assertSame('CanvasView', $this->subject->getTemplatePaths('canvas', 1)['template']);
        self::assertSame('CanvasCard', $this->subject->getTemplatePaths('canvas', 1)['partial']);
        self::assertSame(
            [
                'EXT:records_list_types/Resources/Public/Css/base.css',
                'EXT:records_list_types/Resources/Public/Css/canvas-view.css',
            ],
            $this->subject->getCssFiles('canvas', 1),
        );
        self::assertSame(
            [
                '@webconsulting/records-list-types/GridViewActions.js',
                '@webconsulting/records-list-types/CanvasView.js',
            ],
            $this->subject->getJsModules('canvas', 1),
        );
        self::assertSame(
            ['columns' => ['label', 'datetime', 'teaser'], 'fromTCA' => false],
            $this->subject->getDisplayColumnsConfig('canvas', 1),
        );
        self::assertTrue($this->subject->usesCorePageTranslations('canvas', 1));
        self::assertFalse($this->subject->usesCorePageTranslations('grid', 1));
        self::assertFalse($this->subject->usesCorePageTranslations('compact', 1));
        self::assertFalse($this->subject->usesCorePageTranslations('teaser', 1));
    }

    #[Test]
    public function partialTsconfigOverridePreservesBuiltinViewTypeDefaults(): void
    {
        $this->get(ConnectionPool::class)->getConnectionForTable('pages')->update('pages', [
            'TSconfig' => "mod.web_list.viewMode.types.grid.itemsPerPage = 100\nmod.web_list.viewMode.types.teaser.label = Custom Teaser",
        ], ['uid' => 1]);
        $this->get(CacheManager::class)->getCache('runtime')->flush();
        $this->subject->clearCache();

        $grid = $this->subject->getViewType('grid', 1);
        self::assertNotNull($grid);
        self::assertTrue((bool)($grid['builtin'] ?? false));
        self::assertSame('records_list_types.messages:viewMode.grid', $grid['label'] ?? null);
        self::assertSame('actions-viewmode-tiles', $grid['icon'] ?? null);
        self::assertSame('records_list_types.messages:viewMode.grid.description', $grid['description'] ?? null);
        self::assertSame('GridView', $grid['template'] ?? null);
        self::assertSame('Card', $grid['partial'] ?? null);
        self::assertTrue((bool)($grid['columnsFromTCA'] ?? false));
        self::assertSame(
            [
                'EXT:records_list_types/Resources/Public/Css/base.css',
                'EXT:records_list_types/Resources/Public/Css/grid-view.css',
            ],
            $this->subject->getCssFiles('grid', 1),
        );

        $teaser = $this->subject->getViewType('teaser', 1);
        self::assertNotNull($teaser);
        self::assertTrue((bool)($teaser['builtin'] ?? false));
        self::assertSame('Custom Teaser', $teaser['label'] ?? null);
        self::assertSame('content-news', $teaser['icon'] ?? null);
        self::assertSame('TeaserView', $teaser['template'] ?? null);
        self::assertSame('TeaserCard', $teaser['partial'] ?? null);
        self::assertFalse((bool)($teaser['columnsFromTCA'] ?? true));
        self::assertSame(
            [
                'EXT:records_list_types/Resources/Public/Css/base.css',
                'EXT:records_list_types/Resources/Public/Css/teaser-view.css',
            ],
            $this->subject->getCssFiles('teaser', 1),
        );
    }
}
