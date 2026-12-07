<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Tests\Functional\Service;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;
use Webconsulting\RecordsListTypes\Service\ViewTypeRegistry;

/**
 * Functional tests for ViewTypeRegistry.
 *
 * Tests view type registration, TSconfig merging, and configuration retrieval
 * with a full TYPO3 backend and database.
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
    public function getViewTypesIncludesBuiltinTypes(): void
    {
        $types = $this->subject->getViewTypes(1);

        self::assertArrayHasKey('list', $types);
        self::assertArrayHasKey('grid', $types);
        self::assertArrayHasKey('compact', $types);
        self::assertArrayHasKey('teaser', $types);
        self::assertArrayHasKey('canvas', $types);
    }

    #[Test]
    public function getViewTypesIncludesCustomTypeFromTsconfig(): void
    {
        // Page 5 defines a custom 'kanban' type via TSconfig
        $types = $this->subject->getViewTypes(5);

        self::assertArrayHasKey('kanban', $types);
        self::assertSame('Kanban', $types['kanban']['label']);
        self::assertSame('content-text', $types['kanban']['icon']);
    }

    #[Test]
    public function getViewTypeReturnsConfigForExistingType(): void
    {
        $config = $this->subject->getViewType('grid', 1);

        self::assertNotNull($config);
        self::assertArrayHasKey('label', $config);
        self::assertArrayHasKey('icon', $config);
    }

    #[Test]
    public function getViewTypeReturnsNullForNonexistentType(): void
    {
        self::assertNull($this->subject->getViewType('nonexistent', 1));
    }

    #[Test]
    public function hasViewTypeReturnsTrueForBuiltinType(): void
    {
        self::assertTrue($this->subject->hasViewType('list', 1));
        self::assertTrue($this->subject->hasViewType('grid', 1));
        self::assertTrue($this->subject->hasViewType('compact', 1));
        self::assertTrue($this->subject->hasViewType('teaser', 1));
        self::assertTrue($this->subject->hasViewType('canvas', 1));
    }

    #[Test]
    public function hasViewTypeReturnsTrueForCustomType(): void
    {
        // Page 5 has kanban type
        self::assertTrue($this->subject->hasViewType('kanban', 5));
    }

    #[Test]
    public function hasViewTypeReturnsFalseForMissing(): void
    {
        self::assertFalse($this->subject->hasViewType('nonexistent', 1));
    }

    #[Test]
    public function isBuiltinTypeReturnsTrueForBuiltins(): void
    {
        self::assertTrue($this->subject->isBuiltinType('list'));
        self::assertTrue($this->subject->isBuiltinType('grid'));
        self::assertTrue($this->subject->isBuiltinType('compact'));
        self::assertTrue($this->subject->isBuiltinType('teaser'));
        self::assertTrue($this->subject->isBuiltinType('canvas'));
    }

    #[Test]
    public function isBuiltinTypeReturnsFalseForCustomTypes(): void
    {
        self::assertFalse($this->subject->isBuiltinType('kanban'));
        self::assertFalse($this->subject->isBuiltinType('nonexistent'));
    }

    #[Test]
    public function shouldDelegateToParentReturnsTrueForListType(): void
    {
        // 'list' has handler => 'list'
        self::assertTrue($this->subject->shouldDelegateToParent('list', 1));
    }

    #[Test]
    public function shouldDelegateToParentReturnsFalseForGridType(): void
    {
        self::assertFalse($this->subject->shouldDelegateToParent('grid', 1));
    }

    #[Test]
    public function getDefaultViewTypeReturnsListByDefault(): void
    {
        // Page 1 has no viewMode.default set
        self::assertSame('list', $this->subject->getDefaultViewType(1));
    }

    #[Test]
    public function getDefaultViewTypeReturnsConfiguredDefault(): void
    {
        // Page 2 has: mod.web_list.viewMode.default = grid
        self::assertSame('grid', $this->subject->getDefaultViewType(2));
    }

    #[Test]
    public function getTemplatePathsReturnsExpectedKeysForGrid(): void
    {
        $paths = $this->subject->getTemplatePaths('grid', 1);

        self::assertArrayHasKey('template', $paths);
        self::assertArrayHasKey('partial', $paths);
        self::assertArrayHasKey('templateRootPaths', $paths);
        self::assertArrayHasKey('partialRootPaths', $paths);
        self::assertArrayHasKey('layoutRootPaths', $paths);
        self::assertSame('GridView', $paths['template']);
        self::assertSame('Card', $paths['partial']);
    }

    #[Test]
    public function getTemplatePathsReturnsExpectedKeysForCompact(): void
    {
        $paths = $this->subject->getTemplatePaths('compact', 1);

        self::assertSame('CompactView', $paths['template']);
        self::assertSame('CompactRow', $paths['partial']);
    }

    #[Test]
    public function getTemplatePathsReturnsExpectedKeysForTeaser(): void
    {
        $paths = $this->subject->getTemplatePaths('teaser', 1);

        self::assertSame('TeaserView', $paths['template']);
        self::assertSame('TeaserCard', $paths['partial']);
    }

    #[Test]
    public function getTemplatePathsFallsBackToGridForUnknownType(): void
    {
        $paths = $this->subject->getTemplatePaths('nonexistent', 1);

        self::assertSame('GridView', $paths['template']);
    }

    #[Test]
    public function getTemplatePathsForCustomTypeReturnsCustomTemplate(): void
    {
        // Page 5 has kanban type with template = KanbanView
        $paths = $this->subject->getTemplatePaths('kanban', 5);

        self::assertSame('KanbanView', $paths['template']);
        self::assertSame('KanbanCard', $paths['partial']);
    }

    // ========================================================================
    // CSS loading: base.css + view-specific pattern
    // ========================================================================

    #[Test]
    public function getCssFilesAlwaysIncludesBaseCssFirst(): void
    {
        foreach (['grid', 'compact', 'teaser'] as $type) {
            $files = $this->subject->getCssFiles($type, 1);
            self::assertStringContainsString('base.css', $files[0], "base.css missing for $type");
        }
    }

    #[Test]
    public function getCssFilesReturnsGridViewCssAfterBase(): void
    {
        $files = $this->subject->getCssFiles('grid', 1);

        self::assertCount(2, $files);
        self::assertStringContainsString('base.css', $files[0]);
        self::assertStringContainsString('grid-view.css', $files[1]);
    }

    #[Test]
    public function getCssFilesReturnsCompactViewCssAfterBase(): void
    {
        $files = $this->subject->getCssFiles('compact', 1);

        self::assertCount(2, $files);
        self::assertStringContainsString('base.css', $files[0]);
        self::assertStringContainsString('compact-view.css', $files[1]);
    }

    #[Test]
    public function getCssFilesReturnsTeaserViewCssAfterBase(): void
    {
        $files = $this->subject->getCssFiles('teaser', 1);

        self::assertCount(2, $files);
        self::assertStringContainsString('base.css', $files[0]);
        self::assertStringContainsString('teaser-view.css', $files[1]);
    }

    #[Test]
    public function getCssFilesReturnsOnlyBaseForListType(): void
    {
        // 'list' has no CSS (it delegates to core)
        $files = $this->subject->getCssFiles('list', 1);

        self::assertCount(1, $files);
        self::assertStringContainsString('base.css', $files[0]);
    }

    #[Test]
    public function getCssFilesReturnsOnlyBaseForUnknownType(): void
    {
        $files = $this->subject->getCssFiles('nonexistent', 1);

        self::assertCount(1, $files);
        self::assertStringContainsString('base.css', $files[0]);
    }

    #[Test]
    public function getCssFilesReturnsCustomCssForCustomType(): void
    {
        // Page 5 has kanban type with css = EXT:my_ext/Resources/Public/Css/kanban.css
        $files = $this->subject->getCssFiles('kanban', 5);

        self::assertCount(2, $files);
        self::assertStringContainsString('base.css', $files[0]);
        self::assertStringContainsString('kanban.css', $files[1]);
    }

    // ========================================================================
    // JS module loading
    // ========================================================================

    #[Test]
    public function getJsModulesAlwaysIncludesBaseModule(): void
    {
        foreach (['grid', 'compact', 'teaser'] as $type) {
            $modules = $this->subject->getJsModules($type, 1);
            self::assertContains(
                '@webconsulting/records-list-types/GridViewActions.js',
                $modules,
                "Base JS module missing for $type",
            );
        }
    }

    #[Test]
    public function getJsModulesReturnsBaseForUnknownType(): void
    {
        $modules = $this->subject->getJsModules('nonexistent', 1);

        self::assertContains('@webconsulting/records-list-types/GridViewActions.js', $modules);
    }

    #[Test]
    public function getDisplayColumnsConfigReturnsTcaDefaultForGrid(): void
    {
        $config = $this->subject->getDisplayColumnsConfig('grid', 1);

        self::assertArrayHasKey('columns', $config);
        self::assertArrayHasKey('fromTCA', $config);
        self::assertTrue($config['fromTCA']);
    }

    #[Test]
    public function getDisplayColumnsConfigReturnsFalseFromTcaForTeaser(): void
    {
        $config = $this->subject->getDisplayColumnsConfig('teaser', 1);

        self::assertFalse($config['fromTCA']);
        self::assertNotEmpty($config['columns']);
    }

    #[Test]
    public function getDisplayColumnsConfigReturnsCustomColumnsForCustomType(): void
    {
        // Page 5 kanban: displayColumns = title,status, columnsFromTCA = 0
        $config = $this->subject->getDisplayColumnsConfig('kanban', 5);

        self::assertContains('title', $config['columns']);
        self::assertContains('status', $config['columns']);
        self::assertFalse($config['fromTCA']);
    }

    #[Test]
    public function getAllowedViewTypesFiltersToConfiguredTypes(): void
    {
        // Page 2: allowed = list,grid,compact
        $allowed = $this->subject->getAllowedViewTypes(2);

        self::assertArrayHasKey('list', $allowed);
        self::assertArrayHasKey('grid', $allowed);
        self::assertArrayHasKey('compact', $allowed);
        self::assertArrayNotHasKey('teaser', $allowed);
    }

    #[Test]
    public function getAllowedViewTypesReturnsAllWhenNotConfigured(): void
    {
        // Page 1 inherits default allowed = list,grid,compact,teaser (canvas is opt-in)
        $allowed = $this->subject->getAllowedViewTypes(1);

        self::assertArrayHasKey('list', $allowed);
        self::assertArrayHasKey('grid', $allowed);
        self::assertArrayHasKey('compact', $allowed);
        self::assertArrayHasKey('teaser', $allowed);
        self::assertArrayNotHasKey('canvas', $allowed);
    }

    #[Test]
    public function canvasBuiltinTypeHasExpectedDefaultsAndCorePageTranslationsFlag(): void
    {
        $config = $this->subject->getViewType('canvas', 1);
        self::assertNotNull($config);
        self::assertSame('records_list_types.messages:viewMode.canvas', $config['label']);
        self::assertSame('records_list_types.messages:viewMode.canvas.description', $config['description']);
        self::assertSame('actions-workflow', $config['icon']);

        $paths = $this->subject->getTemplatePaths('canvas', 1);
        self::assertSame('CanvasView', $paths['template']);
        self::assertSame('CanvasCard', $paths['partial']);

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
    public function clearCacheAllowsReloading(): void
    {
        $types1 = $this->subject->getViewTypes(1);
        $this->subject->clearCache();
        $types2 = $this->subject->getViewTypes(1);

        self::assertSame(array_keys($types1), array_keys($types2));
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
