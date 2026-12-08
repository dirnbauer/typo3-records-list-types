<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Tests\Functional\Service;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;
use Webconsulting\RecordsListTypes\Service\ViewModeResolver;

/**
 * Functional tests for ViewModeResolver: view modes, allowed lists,
 * request/preference/TSconfig priority chain, and user preference persistence.
 */
final class ViewModeResolverTest extends FunctionalTestCase
{
    protected array $testExtensionsToLoad = [
        'webconsulting/records-list-types',
    ];

    private ViewModeResolver $subject;

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/Pages.csv');
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/BackendUsers.csv');
        $this->setUpBackendUser(1);
        $this->subject = $this->get(ViewModeResolver::class);
    }

    #[Test]
    public function viewModesAllowedModesToggleAndForcedModeRespectPageTsconfig(): void
    {
        $modes = $this->subject->getViewModes();
        foreach (['list', 'grid', 'compact', 'teaser', 'canvas'] as $builtin) {
            self::assertArrayHasKey($builtin, $modes);
            self::assertTrue($this->subject->isValidMode($builtin));
        }
        self::assertFalse($this->subject->isValidMode('nonexistent'));
        foreach ($modes as $modeId => $config) {
            self::assertArrayHasKey('label', $config, "Mode '$modeId' missing 'label'");
            self::assertArrayHasKey('icon', $config, "Mode '$modeId' missing 'icon'");
            self::assertArrayHasKey('description', $config, "Mode '$modeId' missing 'description'");
        }

        // Page 1 inherits default allowed (canvas is opt-in); page 2 restricts to list,grid,compact.
        $allowedPage1 = $this->subject->getAllowedModes(1);
        self::assertContains('list', $allowedPage1);
        self::assertContains('grid', $allowedPage1);
        self::assertContains('compact', $allowedPage1);
        self::assertContains('teaser', $allowedPage1);
        self::assertNotContains('canvas', $allowedPage1);

        $allowedPage2 = $this->subject->getAllowedModes(2);
        self::assertContains('list', $allowedPage2);
        self::assertContains('grid', $allowedPage2);
        self::assertContains('compact', $allowedPage2);
        self::assertNotContains('teaser', $allowedPage2);
        self::assertTrue($this->subject->isModeAllowed('grid', 2));
        self::assertFalse($this->subject->isModeAllowed('teaser', 2));

        // Toggle visibility & forced mode.
        self::assertTrue($this->subject->shouldShowToggle(1));
        self::assertFalse($this->subject->shouldShowToggle(4));
        self::assertNull($this->subject->getForcedViewMode());
    }

    #[Test]
    public function activeViewModeFollowsResolutionPriorityAcrossRequestPreferencesTableDefaultsAndFallbacks(): void
    {
        $plainRequest = new ServerRequest('https://example.com/typo3/module/records');
        self::assertContains($this->subject->getActiveViewMode($plainRequest, 1), ['list', 'grid', 'compact', 'teaser']);

        // Valid request param wins; invalid request param is ignored.
        $gridRequest = $plainRequest->withQueryParams(['displayMode' => 'grid']);
        self::assertSame('grid', $this->subject->getActiveViewMode($gridRequest, 1));
        $invalidRequest = $plainRequest->withQueryParams(['displayMode' => 'nonexistent']);
        self::assertNotSame('nonexistent', $this->subject->getActiveViewMode($invalidRequest, 1));

        // Per-table TSconfig defaults on page 7, and disallowed table default on page 8 falls back to list.
        $pagesRequest = $plainRequest->withQueryParams(['table' => 'pages']);
        $contentRequest = $plainRequest->withQueryParams(['table' => 'tt_content']);
        self::assertSame('grid', $this->subject->getActiveViewMode($pagesRequest, 7, 'pages'));
        self::assertSame('compact', $this->subject->getActiveViewMode($contentRequest, 7, 'tt_content'));
        self::assertSame('list', $this->subject->getActiveViewMode($pagesRequest, 8, 'pages'));

        // Table default beats global user preference, while table-specific preference beats table default.
        $this->subject->setUserPreference('compact', 7);
        self::assertSame('grid', $this->subject->getActiveViewMode($pagesRequest, 7, 'pages'));
        $this->subject->setUserPreference('compact', 7, 'pages');
        self::assertSame('compact', $this->subject->getActiveViewMode($pagesRequest, 7, 'pages'));
    }

    #[Test]
    public function userPreferencePersistsToBackendUserConfigAndRejectsInvalidMode(): void
    {
        self::assertNull($this->subject->getUserPreference());

        $this->subject->setUserPreference('compact');
        self::assertSame('compact', $GLOBALS['BE_USER']->uc['records_view_mode'] ?? null);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionCode(1735600000);
        $this->subject->setUserPreference('nonexistent_mode');
    }
}
