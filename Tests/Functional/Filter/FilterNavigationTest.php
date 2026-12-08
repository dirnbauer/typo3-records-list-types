<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Tests\Functional\Filter;

use PHPUnit\Framework\Attributes\CoversClass;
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
 * Filter state while an editor moves around: paging, sorting, searching,
 * editing a record, toggling the panel, downloads, and the multi-table overview.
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

    #[Test]
    public function paginationAcrossFilteredPagesPointerResetAndOutOfBoundsPointer(): void
    {
        $this->seedNeedles();

        // Alternative views paginate over matching records only and drop out-of-bounds empty states.
        foreach (['grid', 'compact', 'teaser'] as $viewMode) {
            $seen = [];
            foreach ([1, 2, 3, 4] as $page) {
                $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, self::FILTER, ['pointer' => ['tt_content' => $page]]));
                self::assertSame(7, $list->headingCount('tt_content'));
                self::assertCount($page === 4 ? 1 : 2, $list->uids('tt_content'), $viewMode . ' page ' . $page);
                $seen = array_merge($seen, $this->listed($list, 'tt_content'));
            }
            sort($seen);
            self::assertSame(['needle-1', 'needle-2', 'needle-3', 'needle-4', 'needle-5', 'needle-6', 'needle-7'], $seen, $viewMode);

            $beyond = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, self::FILTER, ['pointer' => ['tt_content' => 9]]));
            self::assertSame(7, $beyond->headingCount('tt_content'));
            self::assertNull($beyond->emptyMessage(), 'Out-of-bounds pointer must not show filtered empty state.');
        }

        // Filter form drops pagination pointer and pagination links preserve active filters across views.
        foreach (['list', 'grid', 'compact', 'teaser'] as $viewMode) {
            $secondPage = $this->renderSecondPage($viewMode);
            $action = $secondPage->filterFormAction();
            self::assertIsString($action);
            self::assertArrayNotHasKey('pointer', RenderedRecordList::queryOf($action));
            $hiddenFields = $secondPage->filterFormHiddenFields();
            self::assertSame([], array_filter(array_keys($hiddenFields), static fn(string $name): bool => str_starts_with($name, 'pointer')));
            self::assertSame((string)self::STORAGE, $hiddenFields['id'] ?? null);
            self::assertSame('tt_content', $hiddenFields['table'] ?? null);
            self::assertSame($viewMode, $hiddenFields['displayMode'] ?? null);
            self::assertSame('1', $hiddenFields['filters'] ?? null);

            $paginationLinks = $viewMode === 'list'
                ? $secondPage->hrefs('a.page-link')
                : array_merge(
                    $secondPage->hrefs('nav.recordlist-pagination a.page-link'),
                    $secondPage->attributeValues('input.recordlist-pagination-input', 'data-pagination-url'),
                );
            self::assertNotSame([], $paginationLinks, 'Pagination is rendered for ' . $viewMode);
            $this->assertEveryUrlKeepsTheFilter($paginationLinks);

            // Submitting the filter form from page 2 restarts on page 1 in alternative views.
            if ($viewMode !== 'list') {
                $query = RenderedRecordList::queryOf($action);
                unset($query['token'], $query['id']);
                $submitted = $this->renderList(self::STORAGE, $query, $hiddenFields + ['recordFilters' => ['tt_content' => ['title' => 'needle', 'hidden' => '']]]);
                self::assertSame(7, $submitted->headingCount('tt_content'));
                self::assertSame('Records 1–2 of 7', $submitted->text('nav.recordlist-pagination .page-item .page-link'));
            }
        }

        // Following the page browser link in classic List view stays filtered.
        $classicPage1 = $this->renderList(self::STORAGE, self::listQuery('tt_content', 'list', self::FILTER));
        self::assertSame(7, $classicPage1->headingCount('tt_content'));
        $nextPageUrl = null;
        foreach ($classicPage1->hrefs('a.page-link') as $href) {
            if ((RenderedRecordList::queryOf($href)['pointer'] ?? null) === '2') {
                $nextPageUrl = $href;
            }
        }
        self::assertIsString($nextPageUrl);
        $nextQuery = RenderedRecordList::queryOf($nextPageUrl);
        unset($nextQuery['token'], $nextQuery['id']);
        $classicPage2 = $this->renderList(self::STORAGE, $nextQuery);
        self::assertSame(7, $classicPage2->headingCount('tt_content'));
    }

    #[Test]
    public function navigationLinksPreserveActiveFiltersAcrossSortingSearchEditViewSwitchDocHeaderAndLanguage(): void
    {
        $this->localizeRecord('pages', self::STORAGE, self::GERMAN);
        $this->seedNeedles();

        foreach (['list', 'grid', 'compact', 'teaser'] as $viewMode) {
            $list = $this->renderSecondPage($viewMode, ['searchTerm' => 'needle']);

            // Sorting links.
            $sortSelector = $viewMode === 'list' ? '#t3-table-tt_content a[href*="sortField="]' : '#t3-table-tt_content a[href*="sort%5Btt_content%5D"]';
            $sortLinks = $list->hrefs($sortSelector);
            self::assertNotSame([], $sortLinks, $viewMode . ' sorting links');
            $this->assertEveryUrlKeepsTheFilter($sortLinks);

            // Search form keeps filter and resets pointer.
            $searchAction = $list->searchFormAction();
            self::assertIsString($searchAction);
            $this->assertEveryUrlKeepsTheFilter([$searchAction]);
            self::assertArrayNotHasKey('pointer', RenderedRecordList::queryOf($searchAction));

            // Edit returnUrls lead back to the filtered page.
            $returnUrls = $list->editReturnUrls('tt_content');
            self::assertNotSame([], $returnUrls, $viewMode . ' edit returnUrls');
            $this->assertEveryUrlKeepsTheFilter($returnUrls);
            if ($viewMode !== 'list') {
                foreach ($returnUrls as $returnUrl) {
                    $query = RenderedRecordList::queryOf($returnUrl);
                    self::assertSame(['tt_content' => '2'], $query['pointer'] ?? null);
                    self::assertSame($viewMode, $query['displayMode'] ?? null);
                }
            }

            // View-switch dropdown links (all 4 modes).
            $viewLinks = array_values(array_filter(
                $list->hrefs('a.dropdown-item'),
                static fn(string $href): bool => isset(RenderedRecordList::queryOf($href)['displayMode'])
                    && !isset(RenderedRecordList::queryOf($href)['sort'])
                    && !isset(RenderedRecordList::queryOf($href)['CB'])
                    && !isset(RenderedRecordList::queryOf($href)['clipBoard'])
                    && !isset(RenderedRecordList::queryOf($href)['searchBox'])
                    && !isset(RenderedRecordList::queryOf($href)['languages'])
                    && (RenderedRecordList::queryOf($href)['filters'] ?? '') !== '0',
            ));
            self::assertCount(4, $viewLinks, $viewMode . ' view switch links');
            $this->assertEveryUrlKeepsTheFilter($viewLinks);

            // DocHeader clipboard and searchBox toggles.
            $toggleLinks = array_values(array_filter(
                $list->hrefs('a.dropdown-item'),
                static fn(string $href): bool => isset(RenderedRecordList::queryOf($href)['clipBoard'])
                    || isset(RenderedRecordList::queryOf($href)['searchBox']),
            ));
            self::assertNotSame([], $toggleLinks);
            $this->assertEveryUrlKeepsTheFilter($toggleLinks);

            // DocHeader language selector keeps filter and view mode, and resets pointer.
            $langLinks = array_values(array_filter(
                $list->hrefs('.module-docheader a.dropdown-item'),
                static fn(string $href): bool => isset(RenderedRecordList::queryOf($href)['languages']),
            ));
            self::assertNotSame([], $langLinks);
            $this->assertEveryUrlKeepsTheFilter($langLinks);
            foreach ($langLinks as $href) {
                $query = RenderedRecordList::queryOf($href);
                self::assertSame($viewMode, $query['displayMode'] ?? null);
                self::assertArrayNotHasKey('pointer', $query, 'Language switches reset the pointer.');
            }
        }
    }

    #[Test]
    public function resetLinkPanelPersistenceAndToggleButtonLifecycle(): void
    {
        $this->seedNeedles();
        $hasToggle = static fn(RenderedRecordList $list): bool => array_filter(
            $list->hrefs('a.dropdown-item'),
            static fn(string $href): bool => isset(RenderedRecordList::queryOf($href)['filters']),
        ) !== [];

        foreach (['list', 'compact'] as $viewMode) {
            // Reset link drops recordFilters & pointer, keeping search, sort, panel open, and viewMode.
            $second = $this->renderSecondPage($viewMode, [
                'searchTerm' => 'needle',
                'sortingMode' => ['tt_content' => 'field'],
                'sort' => ['tt_content' => ['field' => 'header', 'direction' => 'desc']],
            ]);
            $resetUrl = $second->hrefs('form.recordlist-filters a.btn')[0] ?? null;
            self::assertIsString($resetUrl);
            $resetQuery = RenderedRecordList::queryOf($resetUrl);
            self::assertArrayNotHasKey('recordFilters', $resetQuery);
            self::assertArrayNotHasKey('pointer', $resetQuery);
            self::assertSame('needle', $resetQuery['searchTerm'] ?? null);
            self::assertSame(['tt_content' => ['field' => 'header', 'direction' => 'desc']], $resetQuery['sort'] ?? null);
            self::assertSame('1', $resetQuery['filters'] ?? null);
            self::assertSame($viewMode, $resetQuery['displayMode'] ?? null);

            // Toggle button hides panel and clears active filters.
            $hideLinks = array_values(array_filter(
                $second->hrefs('a.dropdown-item'),
                static fn(string $href): bool => (RenderedRecordList::queryOf($href)['filters'] ?? null) === '0',
            ));
            self::assertCount(1, $hideLinks);
            $hideQuery = RenderedRecordList::queryOf($hideLinks[0]);
            self::assertArrayNotHasKey('recordFilters', $hideQuery);
            self::assertSame('tt_content', $hideQuery['table'] ?? null);
            self::assertSame($viewMode, $hideQuery['displayMode'] ?? null);

            // Panel visibility persistence per user + active filters force panel open.
            $plain = ['table' => 'tt_content', 'displayMode' => $viewMode];
            self::assertFalse($this->renderList(self::STORAGE, $plain + ['filters' => '0'])->hasFilterPanel());
            self::assertFalse($this->renderList(self::STORAGE, $plain)->hasFilterPanel(), 'Hidden state remembered.');
            self::assertTrue($this->renderList(self::STORAGE, $plain + ['filters' => '1'])->hasFilterPanel());
            self::assertTrue($this->renderList(self::STORAGE, $plain)->hasFilterPanel(), 'Open state remembered.');
            self::assertFalse($this->renderList(self::STORAGE, $plain + ['filters' => '0'])->hasFilterPanel());

            $forcedOpen = $this->renderList(self::STORAGE, $plain + ['recordFilters' => ['tt_content' => self::FILTER]]);
            self::assertTrue($forcedOpen->hasFilterPanel(), 'Active filters force the panel open.');
            self::assertSame(7, $forcedOpen->headingCount('tt_content'));

            // Toggle button is offered only when a table with filters is selected.
            self::assertTrue($hasToggle($this->renderList(self::STORAGE, $plain)));
            self::assertFalse($hasToggle($this->renderList(self::STORAGE, ['displayMode' => $viewMode])), 'No toggle in overview.');
        }

        // No toggle for a table with filters disabled.
        $this->setPageTsConfig(self::STORAGE, 'mod.web_list.filters.table.tt_content.fields = none');
        foreach (['list', 'compact'] as $viewMode) {
            self::assertFalse($hasToggle($this->renderList(self::STORAGE, ['table' => 'tt_content', 'displayMode' => $viewMode])));
        }
    }

    #[Test]
    public function multiTableOverviewAndEmptyTableEdgeCases(): void
    {
        // Empty table with another table's filters or no configured filters must not claim "filtered".
        foreach (['grid', 'compact'] as $viewMode) {
            $otherTableFilters = $this->renderList(self::STORAGE, [
                'table' => 'tt_content',
                'displayMode' => $viewMode,
                'recordFilters' => ['pages' => ['hidden' => '1']],
            ]);
            self::assertSame('No records found on this page.', $otherTableFilters->emptyMessage());
        }

        $this->setPageTsConfig(self::STORAGE, 'mod.web_list.filters.table.tt_content.fields = none');
        foreach (['grid', 'compact'] as $viewMode) {
            $noConfiguredFilters = $this->renderList(self::STORAGE, [
                'table' => 'tt_content',
                'displayMode' => $viewMode,
                'recordFilters' => ['tt_content' => ['hidden' => '1', 'noSuchFilter' => 'x']],
            ]);
            self::assertSame([], $noConfiguredFilters->filterIds('tt_content'));
            self::assertSame('No records found on this page.', $noConfiguredFilters->emptyMessage());
        }

        // Multi-table overview ignores filter values and shows no panel; expanding a table carries URL filters.
        $this->seedNeedles('mod.web_list.viewMode.itemsLimitPerTable = 50');
        $this->add('sys_category', 'category', ['title' => 'Some category']);

        foreach (['list', 'grid', 'compact', 'teaser'] as $viewMode) {
            $overview = $this->renderList(self::STORAGE, [
                'displayMode' => $viewMode,
                'filters' => '1',
                'recordFilters' => ['tt_content' => self::FILTER, 'sys_category' => ['title' => 'matches nothing']],
            ]);
            self::assertFalse($overview->hasFilterPanel(), $viewMode . ' overview');
            $this->assertListedAndCounted(
                ['needle-1', 'needle-2', 'needle-3', 'needle-4', 'needle-5', 'needle-6', 'needle-7', 'other'],
                $overview,
                'tt_content',
                $viewMode . ' overview',
            );
            $this->assertListedAndCounted(['category'], $overview, 'sys_category', $viewMode . ' overview');
            self::assertNull($overview->emptyMessage());

            if ($viewMode !== 'list') {
                $expandUrl = $overview->hrefs('#t3-table-tt_content .recordlist-heading-title a')[0] ?? null;
                self::assertIsString($expandUrl);
                self::assertSame('tt_content', RenderedRecordList::queryOf($expandUrl)['table'] ?? null);
                $this->assertEveryUrlKeepsTheFilter([$expandUrl]);
            }
        }
    }

    #[Test]
    public function filteredDownloadsExportOnlyMatchingRecordsForAdminAndRootSearchEditor(): void
    {
        $this->seedNeedles();
        $expectedParentUids = array_map(fn(int $n): int => $this->uid('tt_content', 'needle-' . $n), range(1, 7));
        sort($expectedParentUids);

        foreach (['list', 'compact'] as $viewMode) {
            $unfiltered = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode));
            self::assertNull($unfiltered->activeFiltersState(), 'Unfiltered lists must not expose an active-filter marker.');

            $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, self::FILTER));
            self::assertSame(7, $list->headingCount('tt_content'));
            self::assertSame(['table' => 'tt_content', 'values' => self::FILTER], $list->activeFiltersState());

            $settingsUrl = $list->attributeValues('typo3-recordlist-record-download-button', 'url')[0] ?? null;
            self::assertIsString($settingsUrl);
            $arguments = RenderedRecordList::queryOf($settingsUrl);
            unset($arguments['token']);
            $csv = $this->download($arguments + [
                'format' => 'csv',
                'filename' => 'export',
                'allColumns' => '1',
                'rawValues' => '1',
                'recordFilters' => ['tt_content' => self::FILTER],
            ]);

            $exportedParentUids = $this->extractCsvParentUids($csv);
            sort($exportedParentUids);
            self::assertSame($expectedParentUids, $exportedParentUids, $viewMode . ' CSV export');
        }

        // Editor filtered search from root page 0 exports only matching search+filter results.
        $this->logIn(self::EDITOR);
        $rootList = $this->renderList(0, self::listQuery('tt_content', 'list', ['title' => 'Needle 1'], [
            'searchTerm' => 'Needle',
            'search_levels' => '4',
        ]));
        $this->assertListed(['needle-1'], $rootList, 'tt_content');
        $settingsUrl = $rootList->attributeValues('typo3-recordlist-record-download-button', 'url')[0] ?? null;
        self::assertIsString($settingsUrl);
        $arguments = RenderedRecordList::queryOf($settingsUrl);
        unset($arguments['token']);
        $csv = $this->download($arguments + [
            'format' => 'csv',
            'filename' => 'export',
            'allColumns' => '1',
            'rawValues' => '1',
            'recordFilters' => ['tt_content' => ['title' => 'Needle 1']],
        ]);
        self::assertStringContainsString('Needle 1', $csv);
        self::assertStringNotContainsString('Needle 2', $csv);
    }

    /**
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

    /**
     * @return list<int>
     */
    private function extractCsvParentUids(string $csv): array
    {
        $rawLines = preg_split('/\r\n|\r|\n/', trim($csv));
        $lines = array_values(array_filter(
            is_array($rawLines) ? $rawLines : [],
            static fn(string $line): bool => trim($line) !== '',
        ));
        self::assertNotSame([], $lines, 'CSV export must contain a header row.');

        $header = str_getcsv($lines[0], ',', '"', '');
        $uidColumn = array_search('uid', $header, true);
        $parentColumn = array_search('l18n_parent', $header, true);
        self::assertIsInt($uidColumn, 'CSV header must include a uid column.');

        $parentUids = [];
        foreach (array_slice($lines, 1) as $line) {
            $columns = str_getcsv($line, ',', '"', '');
            $parentValue = is_int($parentColumn) ? (int)($columns[$parentColumn] ?? 0) : 0;
            if ($parentValue !== 0) {
                continue;
            }
            $uidValue = $columns[$uidColumn] ?? null;
            if (is_numeric($uidValue)) {
                $parentUids[] = (int)$uidValue;
            }
        }

        return $parentUids;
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
