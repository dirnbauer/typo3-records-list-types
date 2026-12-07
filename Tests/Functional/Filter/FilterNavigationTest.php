<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Tests\Functional\Filter;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Backend\Controller\RecordListDownloadController;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Http\NormalizedParams;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Site\SiteFinder;
use Webconsulting\RecordsListTypes\Controller\RecordListController;
use Webconsulting\RecordsListTypes\EventListener\RecordFilterAdditionalContentListener;
use Webconsulting\RecordsListTypes\EventListener\RecordFilterButtonBarListener;
use Webconsulting\RecordsListTypes\Service\RecordFilterStateService;
use Webconsulting\RecordsListTypes\Service\RecordFilterViewDataFactory;

/**
 * The filter state while an editor moves around: paging, sorting, searching,
 * editing a record, toggling the panel, and the multi-table overview.
 *
 * The fixture holds seven "Needle n" content elements and one other; the page
 * size is two, so the filtered list "title = needle" has four pages.
 */
#[CoversClass(RecordFilterStateService::class)]
#[CoversClass(RecordFilterViewDataFactory::class)]
#[CoversClass(RecordFilterAdditionalContentListener::class)]
#[CoversClass(RecordFilterButtonBarListener::class)]
#[CoversClass(RecordListController::class)]
final class FilterNavigationTest extends AbstractRecordFilterTestCase
{
    private const array FILTER = ['title' => 'needle'];

    // ------------------------------------------------------------------
    // H11: paging
    // ------------------------------------------------------------------

    #[Test]
    #[DataProvider('alternativeViewModes')]
    public function filteredListIsPaginatedOverTheMatchingRecordsOnly(string $viewMode): void
    {
        $this->seedNeedles();

        $seen = [];
        foreach ([1, 2, 3, 4] as $page) {
            $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, self::FILTER, ['pointer' => ['tt_content' => $page]]));
            self::assertSame(7, $list->headingCount('tt_content'));
            self::assertCount($page === 4 ? 1 : 2, $list->uids('tt_content'), 'Rows on page ' . $page);
            $seen = array_merge($seen, $this->listed($list, 'tt_content'));
        }

        sort($seen);
        self::assertSame(['needle-1', 'needle-2', 'needle-3', 'needle-4', 'needle-5', 'needle-6', 'needle-7'], $seen);
    }

    #[Test]
    #[DataProvider('viewModes')]
    public function filterFormDoesNotCarryThePaginationPointer(string $viewMode): void
    {
        $this->seedNeedles();

        $list = $this->renderSecondPage($viewMode);

        $action = $list->filterFormAction();
        self::assertIsString($action);
        self::assertArrayNotHasKey('pointer', RenderedRecordList::queryOf($action));
        $hiddenFields = $list->filterFormHiddenFields();
        self::assertSame([], array_filter(array_keys($hiddenFields), static fn(string $name): bool => str_starts_with($name, 'pointer')));
        self::assertSame((string)self::STORAGE, $hiddenFields['id'] ?? null);
        self::assertSame('tt_content', $hiddenFields['table'] ?? null);
        self::assertSame($viewMode, $hiddenFields['displayMode'] ?? null);
        self::assertSame('1', $hiddenFields['filters'] ?? null);
    }

    #[Test]
    #[DataProvider('alternativeViewModes')]
    public function submittingTheFilterFormFromALaterPageShowsTheFirstPageOfTheNewResult(string $viewMode): void
    {
        $this->seedNeedles();
        $secondPage = $this->renderSecondPage($viewMode);

        // Replay what the browser sends: the form's action URL plus its fields.
        $action = $secondPage->filterFormAction();
        self::assertIsString($action);
        $query = RenderedRecordList::queryOf($action);
        unset($query['token'], $query['id']);
        $body = $secondPage->filterFormHiddenFields() + ['recordFilters' => ['tt_content' => ['title' => 'needle', 'hidden' => '']]];
        $list = $this->renderList(self::STORAGE, $query, $body);

        self::assertSame(7, $list->headingCount('tt_content'));
        self::assertSame(
            'Records 1–2 of 7',
            $list->text('nav.recordlist-pagination .page-item .page-link'),
            'The list starts again at the first page.',
        );
    }

    #[Test]
    #[DataProvider('alternativeViewModes')]
    public function paginationLinksKeepTheFilter(string $viewMode): void
    {
        $this->seedNeedles();

        $list = $this->renderSecondPage($viewMode);

        $links = array_merge(
            $list->hrefs('nav.recordlist-pagination a.page-link'),
            $list->attributeValues('input.recordlist-pagination-input', 'data-pagination-url'),
        );
        self::assertNotSame([], $links, 'Fixture check: pagination is rendered.');
        $this->assertEveryUrlKeepsTheFilter($links);
    }

    /**
     * H11, confirmed for the classic List View. The page browser is rendered
     * by core's DatabaseRecordList::renderListNavigation() from listURL(),
     * which only knows id, table, searchTerm, search_levels, sortField,
     * sortRev and languages. "recordFilters" exists nowhere but in the
     * request (RecordFilterStateService::getActiveValuesForTable()), so the
     * second page of a filtered list is the second page of the unfiltered one.
     */
    #[Test]
    #[Group('filter-defect')]
    public function paginationLinksOfTheClassicListViewKeepTheFilter(): void
    {
        $this->seedNeedles();

        $list = $this->renderSecondPage('list');

        $links = $list->hrefs('a.page-link');
        self::assertNotSame([], $links, 'Fixture check: pagination is rendered.');
        $this->assertEveryUrlKeepsTheFilter($links);
    }

    /**
     * The visible consequence of the defect above: following the "next page"
     * link of a filtered classic list.
     */
    #[Test]
    #[Group('filter-defect')]
    public function followingThePageBrowserOfTheClassicListViewStaysInTheFilteredList(): void
    {
        $this->seedNeedles();
        $firstPage = $this->renderList(self::STORAGE, self::listQuery('tt_content', 'list', self::FILTER));
        self::assertSame(7, $firstPage->headingCount('tt_content'), 'Fixture check: the first page is filtered.');

        $nextPageUrl = null;
        foreach ($firstPage->hrefs('a.page-link') as $href) {
            if ((RenderedRecordList::queryOf($href)['pointer'] ?? null) === '2') {
                $nextPageUrl = $href;
            }
        }
        self::assertIsString($nextPageUrl, 'Fixture check: a link to page 2 exists.');
        $query = RenderedRecordList::queryOf($nextPageUrl);
        unset($query['token'], $query['id']);
        $secondPage = $this->renderList(self::STORAGE, $query);

        self::assertSame(
            7,
            $secondPage->headingCount('tt_content'),
            'Page 2 must still be filtered by "title = needle" (7 of the 8 records).',
        );
    }

    /**
     * New finding. The pointer is taken as is; a page beyond the last one
     * yields no rows and the single-table view then renders the empty state
     * for "the filters match nothing" while the heading reports matches
     * (Classes/Controller/RecordListController.php:548-559 and 746). It happens
     * when records leave the result while the editor is on the last page.
     */
    #[Test]
    #[Group('filter-defect')]
    #[DataProvider('alternativeViewModes')]
    public function pointerBeyondTheLastPageDoesNotClaimThatNothingMatches(string $viewMode): void
    {
        $this->seedNeedles();

        $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, self::FILTER, ['pointer' => ['tt_content' => 9]]));

        self::assertSame(7, $list->headingCount('tt_content'));
        self::assertNull(
            $list->emptyMessage(),
            'Seven records match, but page 9 of 4 shows the empty state for a filter without matches.',
        );
    }

    // ------------------------------------------------------------------
    // H11: sorting, searching, editing, switching the view
    // ------------------------------------------------------------------

    #[Test]
    #[DataProvider('alternativeViewModes')]
    public function sortingLinksKeepTheFilter(string $viewMode): void
    {
        $this->seedNeedles();

        $list = $this->renderSecondPage($viewMode);

        $links = $list->hrefs('#t3-table-tt_content a[href*="sort%5Btt_content%5D"]');
        self::assertNotSame([], $links, 'Fixture check: sorting links are rendered.');
        $this->assertEveryUrlKeepsTheFilter($links);
    }

    /**
     * H11, confirmed for the classic List View: the column header sort links
     * come from core's listURL() and drop "recordFilters".
     */
    #[Test]
    #[Group('filter-defect')]
    public function sortingLinksOfTheClassicListViewKeepTheFilter(): void
    {
        $this->seedNeedles();

        $list = $this->renderSecondPage('list');

        $links = $list->hrefs('#t3-table-tt_content a[href*="sortField="]');
        self::assertNotSame([], $links, 'Fixture check: sorting links are rendered.');
        $this->assertEveryUrlKeepsTheFilter($links);
    }

    #[Test]
    #[DataProvider('viewModes')]
    public function searchFormKeepsTheFilter(string $viewMode): void
    {
        $this->seedNeedles();

        $list = $this->renderSecondPage($viewMode, ['searchTerm' => 'needle']);

        $action = $list->searchFormAction();
        self::assertIsString($action, 'Fixture check: the search box is rendered.');
        $this->assertEveryUrlKeepsTheFilter([$action]);
        self::assertArrayNotHasKey('pointer', RenderedRecordList::queryOf($action), 'A new search starts on the first page.');
    }

    #[Test]
    #[DataProvider('alternativeViewModes')]
    public function editReturnUrlsLeadBackToTheFilteredPage(string $viewMode): void
    {
        $this->seedNeedles();

        $list = $this->renderSecondPage($viewMode);

        $returnUrls = $list->editReturnUrls('tt_content');
        self::assertNotSame([], $returnUrls, 'Fixture check: edit links are rendered.');
        $this->assertEveryUrlKeepsTheFilter($returnUrls);
        foreach ($returnUrls as $returnUrl) {
            $query = RenderedRecordList::queryOf($returnUrl);
            self::assertSame(['tt_content' => '2'], $query['pointer'] ?? null);
            self::assertSame($viewMode, $query['displayMode'] ?? null);
        }
    }

    /**
     * H11, confirmed for the classic List View: the edit links are rendered
     * by core with returnUrl = listURL(), so closing the edit form returns to
     * the unfiltered list.
     */
    #[Test]
    #[Group('filter-defect')]
    public function editReturnUrlsOfTheClassicListViewLeadBackToTheFilteredPage(): void
    {
        $this->seedNeedles();

        $list = $this->renderSecondPage('list');

        $returnUrls = $list->editReturnUrls('tt_content');
        self::assertNotSame([], $returnUrls, 'Fixture check: edit links are rendered.');
        $this->assertEveryUrlKeepsTheFilter($returnUrls);
    }

    #[Test]
    #[DataProvider('viewModes')]
    public function viewSwitchLinksKeepTheFilter(string $viewMode): void
    {
        $this->seedNeedles();

        $list = $this->renderSecondPage($viewMode);

        $links = array_values(array_filter(
            $list->hrefs('a.dropdown-item'),
            static fn(string $href): bool => isset(RenderedRecordList::queryOf($href)['displayMode'])
                && !isset(RenderedRecordList::queryOf($href)['sort'])
                && !isset(RenderedRecordList::queryOf($href)['CB'])
                && (RenderedRecordList::queryOf($href)['filters'] ?? '') !== '0',
        ));
        self::assertCount(4, $links, 'Fixture check: one link per view mode.');
        $this->assertEveryUrlKeepsTheFilter($links);
    }

    /**
     * New finding (H11). The "View" dropdown in the docheader is filled by
     * core's getDocHeaderButtons(); its "Show search" and "Show clipboard"
     * toggles are built by createModuleUri() from id, table and searchTerm
     * only. The extension reuses that method for the alternative views
     * (Classes/Controller/RecordListController.php:384) and never adds its
     * own state, so toggling the clipboard or the search box drops the
     * active filter (and the displayMode) in every view.
     */
    #[Test]
    #[Group('filter-defect')]
    #[DataProvider('viewModes')]
    public function docHeaderTogglesKeepTheFilter(string $viewMode): void
    {
        $this->seedNeedles();

        $list = $this->renderSecondPage($viewMode);

        $links = array_values(array_filter(
            $list->hrefs('a.dropdown-item'),
            static fn(string $href): bool => isset(RenderedRecordList::queryOf($href)['clipBoard'])
                || isset(RenderedRecordList::queryOf($href)['searchBox']),
        ));
        self::assertNotSame([], $links, 'Fixture check: the search and clipboard toggles are rendered.');
        $this->assertEveryUrlKeepsTheFilter($links);
    }

    /**
     * New finding. The download button comes from core's
     * DatabaseRecordList::createActionButtonDownload(); its arguments are id,
     * table, searchString, searchLevels, sortField and sortRev. The download
     * request therefore reaches RecordFilterQueryListener without
     * "recordFilters" and exports every record of the table, while the
     * button label announces the filtered number ("Download 7 records").
     */
    #[Test]
    #[Group('filter-defect')]
    #[DataProvider('viewModes')]
    public function downloadOfAFilteredListContainsTheFilteredRecordsOnly(string $viewMode): void
    {
        $this->seedNeedles();
        $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, self::FILTER));
        self::assertSame(7, $list->headingCount('tt_content'), 'Fixture check: the list is filtered.');
        $settingsUrl = $list->attributeValues('typo3-recordlist-record-download-button', 'url')[0] ?? null;
        self::assertIsString($settingsUrl, 'Fixture check: the download button is rendered.');
        $announced = $list->attributeValues('typo3-recordlist-record-download-button', 'ok')[0] ?? '';

        // The download dialog posts the arguments of its settings URL plus the chosen format.
        $arguments = RenderedRecordList::queryOf($settingsUrl);
        unset($arguments['token']);
        $csv = $this->download($arguments + ['format' => 'csv', 'filename' => 'export', 'allColumns' => '1', 'rawValues' => '1']);

        self::assertSame(
            ['needle records' => 7, 'other records' => 0],
            ['needle records' => substr_count($csv, 'Needle '), 'other records' => substr_count($csv, 'Other')],
            'The button says "' . $announced . '"; the export must hold the same seven records.',
        );
    }

    // ------------------------------------------------------------------
    // Reset, panel visibility, toggle button
    // ------------------------------------------------------------------

    #[Test]
    #[DataProvider('viewModes')]
    public function resetLinkDropsTheFiltersAndThePointerButKeepsSearchAndSorting(string $viewMode): void
    {
        $this->seedNeedles();

        $list = $this->renderSecondPage($viewMode, [
            'searchTerm' => 'needle',
            'sortingMode' => ['tt_content' => 'field'],
            'sort' => ['tt_content' => ['field' => 'header', 'direction' => 'desc']],
        ]);

        $resetUrl = $list->hrefs('form.recordlist-filters a.btn')[0] ?? null;
        self::assertIsString($resetUrl);
        $query = RenderedRecordList::queryOf($resetUrl);
        self::assertArrayNotHasKey('recordFilters', $query);
        self::assertArrayNotHasKey('pointer', $query);
        self::assertSame('needle', $query['searchTerm'] ?? null);
        self::assertSame(['tt_content' => ['field' => 'header', 'direction' => 'desc']], $query['sort'] ?? null);
        self::assertSame('1', $query['filters'] ?? null, 'The panel stays open after a reset.');
        self::assertSame($viewMode, $query['displayMode'] ?? null);
    }

    #[Test]
    #[DataProvider('viewModes')]
    public function panelVisibilityIsRememberedPerUserAndActiveFiltersForceThePanel(string $viewMode): void
    {
        $this->seedNeedles();
        $plain = ['table' => 'tt_content', 'displayMode' => $viewMode];

        self::assertFalse($this->renderList(self::STORAGE, $plain)->hasFilterPanel(), 'Hidden by default.');
        self::assertTrue($this->renderList(self::STORAGE, $plain + ['filters' => '1'])->hasFilterPanel(), 'Shown on request.');
        self::assertTrue($this->renderList(self::STORAGE, $plain)->hasFilterPanel(), 'The choice is remembered.');
        self::assertFalse($this->renderList(self::STORAGE, $plain + ['filters' => '0'])->hasFilterPanel(), 'Hidden on request.');
        self::assertFalse($this->renderList(self::STORAGE, $plain)->hasFilterPanel(), 'The choice is remembered.');

        $filtered = $this->renderList(self::STORAGE, $plain + ['recordFilters' => ['tt_content' => self::FILTER]]);
        self::assertTrue($filtered->hasFilterPanel(), 'Active filter values show the panel even when it is switched off.');
        self::assertSame(7, $filtered->headingCount('tt_content'));
    }

    #[Test]
    #[DataProvider('viewModes')]
    public function toggleButtonHidesThePanelAndClearsTheFilters(string $viewMode): void
    {
        $this->seedNeedles();

        $list = $this->renderSecondPage($viewMode);

        $toggle = array_values(array_filter(
            $list->hrefs('a.dropdown-item'),
            static fn(string $href): bool => (RenderedRecordList::queryOf($href)['filters'] ?? null) === '0',
        ));
        self::assertCount(1, $toggle, 'Exactly one "hide filters" link is rendered while the panel is open.');
        $query = RenderedRecordList::queryOf($toggle[0]);
        self::assertArrayNotHasKey('recordFilters', $query, 'Hiding the panel must not leave an invisible filter active.');
        self::assertSame('tt_content', $query['table'] ?? null);
        self::assertSame($viewMode, $query['displayMode'] ?? null);
    }

    #[Test]
    #[DataProvider('viewModes')]
    public function toggleButtonIsOnlyOfferedWhenATableWithFiltersIsSelected(string $viewMode): void
    {
        $this->seedNeedles();
        $hasToggle = static fn(RenderedRecordList $list): bool => array_filter(
            $list->hrefs('a.dropdown-item'),
            static fn(string $href): bool => isset(RenderedRecordList::queryOf($href)['filters']),
        ) !== [];

        self::assertTrue($hasToggle($this->renderList(self::STORAGE, ['table' => 'tt_content', 'displayMode' => $viewMode])));
        self::assertFalse($hasToggle($this->renderList(self::STORAGE, ['displayMode' => $viewMode])), 'No toggle in the multi-table overview.');

        $this->setPageTsConfig(self::STORAGE, 'mod.web_list.filters.table.tt_content.fields = none');
        self::assertFalse($hasToggle($this->renderList(self::STORAGE, ['table' => 'tt_content', 'displayMode' => $viewMode])), 'No toggle for a table without filters.');
    }

    // ------------------------------------------------------------------
    // H6: filter values without a selected table
    // ------------------------------------------------------------------

    #[Test]
    #[DataProvider('viewModes')]
    public function multiTableOverviewIgnoresFilterValuesAndShowsNoPanel(string $viewMode): void
    {
        $this->seedNeedles('mod.web_list.viewMode.itemsLimitPerTable = 50');
        $this->add('sys_category', 'category', ['title' => 'Some category']);

        $list = $this->renderList(self::STORAGE, [
            'displayMode' => $viewMode,
            'filters' => '1',
            'recordFilters' => ['tt_content' => self::FILTER, 'sys_category' => ['title' => 'matches nothing']],
        ]);

        self::assertFalse($list->hasFilterPanel(), 'Filters are scoped to a selected table.');
        $this->assertListedAndCounted(
            ['needle-1', 'needle-2', 'needle-3', 'needle-4', 'needle-5', 'needle-6', 'needle-7', 'other'],
            $list,
            'tt_content',
            'Without a selected table the content elements are not filtered.',
        );
        $this->assertListedAndCounted(['category'], $list, 'sys_category');
        self::assertNull($list->emptyMessage(), 'No table claims to be filtered.');
    }

    #[Test]
    #[DataProvider('alternativeViewModes')]
    public function expandingATableFromTheOverviewAppliesTheFilterValuesCarriedInTheUrl(string $viewMode): void
    {
        $this->seedNeedles();

        $overview = $this->renderList(self::STORAGE, [
            'displayMode' => $viewMode,
            'recordFilters' => ['tt_content' => self::FILTER],
        ]);
        $expandUrl = $overview->hrefs('#t3-table-tt_content .recordlist-heading-title a')[0] ?? null;
        self::assertIsString($expandUrl);
        $query = RenderedRecordList::queryOf($expandUrl);

        self::assertSame('tt_content', $query['table'] ?? null);
        $this->assertEveryUrlKeepsTheFilter([$expandUrl]);
        self::assertSame(8, $overview->headingCount('tt_content'), 'The overview itself counts unfiltered.');
    }

    /**
     * H6, confirmed in the single-table view. hasActiveValuesForTable() only
     * looks at the request (Classes/Service/RecordFilterStateService.php:82-99)
     * and the controller hands its result to buildEmptyState()
     * (Classes/Controller/RecordListController.php:533 and 746) without asking
     * whether any of the submitted ids is a configured filter. A value for a
     * filter that is disabled, removed or unknown is not applied, yet an empty
     * table then says that "the current filters" match nothing.
     */
    #[Test]
    #[Group('filter-defect')]
    #[DataProvider('alternativeViewModes')]
    public function emptyTableIsNotReportedAsFilteredWhenNoSubmittedValueBelongsToAFilter(string $viewMode): void
    {
        $this->setPageTsConfig(self::STORAGE, 'mod.web_list.filters.table.tt_content.fields = none');

        $list = $this->renderList(self::STORAGE, [
            'table' => 'tt_content',
            'displayMode' => $viewMode,
            'recordFilters' => ['tt_content' => ['hidden' => '1', 'noSuchFilter' => 'x']],
        ]);

        self::assertSame([], $list->filterIds('tt_content'), 'Fixture check: the table offers no filter.');
        self::assertSame(
            'No records found on this page.',
            $list->emptyMessage(),
            'The page holds no content elements and no filter exists, so nothing was filtered.',
        );
    }

    #[Test]
    #[DataProvider('alternativeViewModes')]
    public function filterValuesOfAnotherTableDoNotMarkTheSelectedTableAsFiltered(string $viewMode): void
    {
        $list = $this->renderList(self::STORAGE, [
            'table' => 'tt_content',
            'displayMode' => $viewMode,
            'recordFilters' => ['pages' => ['hidden' => '1']],
        ]);

        self::assertSame('No records found on this page.', $list->emptyMessage());
    }

    // ------------------------------------------------------------------
    // Fixtures and helpers
    // ------------------------------------------------------------------

    /**
     * Runs core's record download for the given form values and returns the file content.
     *
     * @param array<string, mixed> $formValues
     */
    private function download(array $formValues): string
    {
        $request = (new ServerRequest('https://example.test/typo3/record/download', 'POST'))
            ->withParsedBody($formValues)
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE)
            ->withAttribute('site', $this->get(SiteFinder::class)->getSiteByPageId(self::STORAGE));
        $request = $request->withAttribute('normalizedParams', NormalizedParams::createFromRequest($request));
        $GLOBALS['TYPO3_REQUEST'] = $request;
        $controller = $this->get(RecordListDownloadController::class);
        self::assertInstanceOf(RecordListDownloadController::class, $controller);

        return (string)$controller->handleDownloadRequest($request)->getBody();
    }

    private function seedNeedles(string $additionalTsConfig = ''): void
    {
        $this->setPageTsConfig(self::STORAGE, implode("\n", [
            'mod.web_list.viewMode.itemsPerPage = 2',
            'mod.web_list.itemsLimitSingleTable = 2',
            $additionalTsConfig,
        ]));
        foreach (range(1, 7) as $number) {
            $this->add('tt_content', 'needle-' . $number, ['header' => 'Needle ' . $number, 'CType' => 'text']);
        }
        $this->add('tt_content', 'other', ['header' => 'Other', 'CType' => 'text']);
    }

    /**
     * The second page of the list filtered by "title = needle". The classic
     * List View uses core's scalar pointer, the other views one per table.
     *
     * @param array<string, mixed> $additional
     */
    private function renderSecondPage(string $viewMode, array $additional = []): RenderedRecordList
    {
        $pointer = $viewMode === 'list' ? 2 : ['tt_content' => 2];

        return $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, self::FILTER, ['pointer' => $pointer] + $additional));
    }

    /**
     * @param list<string> $urls
     */
    private function assertEveryUrlKeepsTheFilter(array $urls): void
    {
        $withoutFilter = [];
        foreach ($urls as $url) {
            $recordFilters = RenderedRecordList::queryOf($url)['recordFilters'] ?? null;
            if (!is_array($recordFilters) || ($recordFilters['tt_content'] ?? null) !== self::FILTER) {
                $withoutFilter[] = (string)preg_replace('/token=[0-9a-f]+&?/', '', html_entity_decode($url));
            }
        }

        self::assertSame(
            [],
            array_values(array_unique($withoutFilter)),
            'These URLs lose recordFilters[tt_content][title]=needle.',
        );
    }
}
