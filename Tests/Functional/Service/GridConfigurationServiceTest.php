<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Tests\Functional\Service;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;
use Webconsulting\RecordsListTypes\Service\GridConfigurationService;

/**
 * Functional tests for GridConfigurationService: TSconfig parsing for
 * per-table field mappings, fallbacks, preview flags, column counts, and caching.
 */
final class GridConfigurationServiceTest extends FunctionalTestCase
{
    protected array $testExtensionsToLoad = [
        'webconsulting/records-list-types',
    ];

    private GridConfigurationService $subject;

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/Pages.csv');
        $this->subject = $this->get(GridConfigurationService::class);
    }

    #[Test]
    public function tableConfigResolvesTsconfigDefaultsTcaFallbackPreviewAndCaching(): void
    {
        // Explicit TSconfig on page 3.
        $page3Content = $this->subject->getTableConfig('tt_content', 3);
        self::assertSame('header', $page3Content['titleField']);
        self::assertSame('bodytext', $page3Content['descriptionField']);
        self::assertSame('image', $page3Content['imageField']);
        self::assertTrue($this->subject->hasImageField('tt_content', 3));

        // Caching & clearCache.
        self::assertSame($page3Content, $this->subject->getTableConfig('tt_content', 3));
        $this->subject->clearCache();
        self::assertSame('header', $this->subject->getTableConfig('tt_content', 3)['titleField']);

        // Default page.tsconfig for pages + TCA fallback for tt_content on page 1.
        $page1Pages = $this->subject->getTableConfig('pages', 1);
        self::assertSame('abstract', $page1Pages['descriptionField']);
        self::assertSame('media', $page1Pages['imageField']);
        self::assertTrue($page1Pages['preview']);
        self::assertTrue($this->subject->isPreviewEnabled('pages', 1));

        $page1Content = $this->subject->getTableConfig('tt_content', 1);
        self::assertSame('header', $page1Content['titleField']);
        self::assertIsString($page1Content['hiddenField']);

        // Preview disabled on page 6.
        self::assertFalse($this->subject->getTableConfig('tt_content', 6)['preview']);
        self::assertFalse($this->subject->isPreviewEnabled('tt_content', 6));

        // Unknown table falls back to uid with null optional fields.
        $unknown = $this->subject->getTableConfig('tx_nonexistent_table', 1);
        self::assertSame('uid', $unknown['titleField']);
        self::assertNull($unknown['descriptionField']);
        self::assertNull($unknown['imageField']);
        self::assertFalse($this->subject->hasImageField('tx_nonexistent_table', 1));
    }

    #[Test]
    public function globalConfigColumnCountAndConfiguredTablesReadPageTsconfig(): void
    {
        self::assertSame(3, $this->subject->getColumnCount(3));
        self::assertSame(4, $this->subject->getColumnCount(1));

        $global = $this->subject->getGlobalConfig(1);
        self::assertIsInt($global['cols']);
        self::assertIsString($global['default']);
        self::assertIsArray($global['allowedViews']);

        $page3Tables = $this->subject->getConfiguredTables(3);
        self::assertContains('tt_content', $page3Tables);
        self::assertContains('pages', $page3Tables);

        $page1Tables = $this->subject->getConfiguredTables(1);
        self::assertContains('pages', $page1Tables);
        self::assertContains('tt_content', $page1Tables);
        self::assertContains('fe_users', $page1Tables);
        self::assertContains('tx_news_domain_model_news', $page1Tables);
    }
}
