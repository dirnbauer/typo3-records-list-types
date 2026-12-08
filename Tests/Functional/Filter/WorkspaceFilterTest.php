<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Tests\Functional\Filter;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Webconsulting\RecordsListTypes\Controller\RecordListController;
use Webconsulting\RecordsListTypes\EventListener\RecordFilterQueryListener;
use Webconsulting\RecordsListTypes\Service\RecordFilterQueryService;

/**
 * Filters inside a workspace: a filter must return exactly the records whose
 * row as shown in that workspace (after BackendUtility::workspaceOL())
 * satisfies it. Versions of other workspaces never matter, and workspace
 * versions never leak into LIVE.
 *
 * Matrix of record states for one filterable property:
 *   label              LIVE              workspace 1            shown on the page in WS 1
 *   unchanged-match    match             -                      yes, matches
 *   unchanged-miss     miss              -                      yes, misses
 *   changed-to-match   miss              changed to match       yes, matches
 *   changed-to-miss    match             changed to miss        yes, misses
 *   deleted-match      match             deleted                yes (delete placeholder), matches
 *   moved-away-match   match             moved to another page  no
 *   moved-in-match     match, other page moved to this page     yes, matches
 *   new-match          -                 created, matches       yes, matches
 *   new-miss           -                 created, misses        yes, misses
 *   other-ws-to-match  miss              - (WS 2: match)        yes, misses
 *   other-ws-new-match -                 - (WS 2: created)      no
 */
#[CoversClass(RecordFilterQueryService::class)]
#[CoversClass(RecordFilterQueryListener::class)]
#[CoversClass(RecordListController::class)]
final class WorkspaceFilterTest extends AbstractRecordFilterTestCase
{
    /** Records that must be listed in workspace 1 when the filter is active. */
    private const array EXPECTED_IN_WORKSPACE = ['unchanged-match', 'changed-to-match', 'deleted-match', 'moved-in-match', 'new-match'];

    /** Records that must be listed in LIVE when the filter is active. */
    private const array EXPECTED_IN_LIVE = ['unchanged-match', 'changed-to-miss', 'deleted-match', 'moved-away-match'];

    /** Everything the page shows in workspace 1 without a filter. */
    private const array ALL_IN_WORKSPACE = [
        'unchanged-match', 'unchanged-miss', 'changed-to-match', 'changed-to-miss', 'deleted-match',
        'moved-in-match', 'new-match', 'new-miss', 'other-ws-to-match',
    ];

    private int $category = 0;

    #[Test]
    #[DataProvider('allProperties')]
    public function filterMatchesOverlaidRowsInWorkspaceAndIgnoresWorkspaceVersionsInLive(string $property): void
    {
        $filter = $this->seedStates($property);
        $views = $property === 'text' ? ['list', 'grid', 'compact', 'teaser'] : ['list', 'compact'];

        // In LIVE, workspace versions must never influence the listed records or counts.
        foreach ($views as $viewMode) {
            $live = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, $filter));
            $this->assertListedAndCounted(self::EXPECTED_IN_LIVE, $live, 'tt_content', 'LIVE ' . $property . ' (' . $viewMode . ')');
        }

        // In WORKSPACE 1, filters evaluate against workspace-overlaid rows and ignore WS 2.
        $this->switchWorkspace(self::WORKSPACE);
        foreach ($views as $viewMode) {
            $ws = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, $filter));
            $this->assertListedAndCounted(self::EXPECTED_IN_WORKSPACE, $ws, 'tt_content', 'WS1 ' . $property . ' (' . $viewMode . ')');
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function allProperties(): iterable
    {
        foreach (['text', 'boolean', 'dateRange', 'select', 'category'] as $property) {
            yield $property => [$property];
        }
    }

    #[Test]
    public function unfilteredPaginatedCombinedEmptyAndNonAsciiWorkspaceListsWorkConsistently(): void
    {
        $filter = $this->seedStates('text');
        $this->switchWorkspace(self::WORKSPACE);

        // Unfiltered workspace list shows every record once and counts what it shows.
        foreach (['grid', 'compact', 'teaser'] as $viewMode) {
            $unfiltered = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode));
            $this->assertListed(self::ALL_IN_WORKSPACE, $unfiltered, 'tt_content', $viewMode);
            self::assertSame(count($unfiltered->uids('tt_content')), $unfiltered->headingCount('tt_content'), $viewMode);

            $empty = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['title' => 'matches nothing']));
            $this->assertListedAndCounted([], $empty, 'tt_content', $viewMode);
            self::assertSame('No records match the current filters.', $empty->emptyMessage());
            self::assertTrue($empty->hasFilterPanel());
        }

        // Filtered workspace pagination over sorted matching rows.
        $this->setPageTsConfig(self::STORAGE, implode("\n", [
            'mod.web_list.viewMode.itemsPerPage = 2',
            'mod.web_list.filters.table.tt_content.fields = title,dateRange,hidden,categories',
        ]));
        $sorting = ['sortingMode' => ['tt_content' => 'field'], 'sort' => ['tt_content' => ['field' => 'header', 'direction' => 'asc']]];
        foreach (['grid', 'compact'] as $viewMode) {
            $pages = [];
            foreach ([1, 2, 3] as $page) {
                $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, $filter, $sorting + ['pointer' => ['tt_content' => $page]]));
                self::assertSame(5, $list->headingCount('tt_content'), $viewMode . ' page ' . $page);
                $pages[$page] = $this->listed($list, 'tt_content');
            }
            self::assertSame([
                1 => ['changed-to-match', 'deleted-match'],
                2 => ['moved-in-match', 'new-match'],
                3 => ['unchanged-match'],
            ], $pages, $viewMode);
        }

        // Combined AND filters inside a workspace.
        $this->setPageTsConfig(self::STORAGE, 'mod.web_list.viewMode.itemsPerPage = 50');
        $this->modifyRecord('tt_content', $this->uid('tt_content', 'changed-to-match'), ['hidden' => 1]);
        $this->modifyRecord('tt_content', $this->uid('tt_content', 'new-match'), ['hidden' => 1]);
        $this->modifyRecord('tt_content', $this->uid('tt_content', 'new-miss'), ['hidden' => 1]);
        foreach (['grid', 'compact'] as $viewMode) {
            $combined = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['title' => 'needle', 'hidden' => '1']));
            $this->assertListedAndCounted(['changed-to-match', 'new-match'], $combined, 'tt_content', $viewMode);
        }

        // Non-ASCII text filter parity between LIVE and workspace.
        $this->switchWorkspace(self::LIVE);
        $this->add('tt_content', 'umlaut', ['header' => 'Ärger im Büro', 'CType' => 'text']);
        $results = [];
        foreach (['ärger', 'arger'] as $term) {
            foreach (['LIVE' => self::LIVE, 'workspace' => self::WORKSPACE] as $name => $workspace) {
                $this->switchWorkspace($workspace);
                $results[$term][$name] = $this->listed(
                    $this->renderList(self::STORAGE, self::listQuery('tt_content', 'compact', ['title' => $term])),
                    'tt_content',
                );
            }
        }
        self::assertSame($results['ärger']['LIVE'], $results['ärger']['workspace']);
        self::assertSame($results['arger']['LIVE'], $results['arger']['workspace']);
        if ($this->databasePlatformName() !== 'SQLite') {
            self::assertSame(['umlaut'], $results['ärger']['LIVE']);
            self::assertSame(['umlaut'], $results['ärger']['workspace']);
        }
    }

    #[Test]
    public function workspaceSortingHandlesTieBreakingClearedNullableFieldAndOverlaidSortby(): void
    {
        $this->setPageTsConfig(self::STORAGE, 'mod.web_list.viewMode.itemsPerPage = 2');

        // 1. Equal sort values break ties deterministically by shownUid across pages.
        foreach (range(1, 5) as $index) {
            $this->add('tt_content', 'same-' . $index, ['header' => 'Same title', 'CType' => 'text']);
        }
        // Set explicit deterministic live sorting values for overlaid sortby test on SECOND_STORAGE.
        $first = $this->add('tt_content', 'first', ['header' => 'First', 'CType' => 'text'], self::SECOND_STORAGE);
        $second = $this->add('tt_content', 'second', ['header' => 'Second', 'CType' => 'text'], self::SECOND_STORAGE);
        $third = $this->add('tt_content', 'third', ['header' => 'Third', 'CType' => 'text'], self::SECOND_STORAGE);
        $this->connection('tt_content')->update('tt_content', ['sorting' => 100], ['uid' => $first]);
        $this->connection('tt_content')->update('tt_content', ['sorting' => 200], ['uid' => $second]);
        $this->connection('tt_content')->update('tt_content', ['sorting' => 300], ['uid' => $third]);
        $this->setPageTsConfig(self::SECOND_STORAGE, 'mod.web_list.viewMode.itemsPerPage = 2');

        // Nullable date records on ITEM_TABLE.
        $this->add(self::ITEM_TABLE, 'early', ['name' => 'Early', 'native_date' => '2026-01-10']);
        $cleared = $this->add(self::ITEM_TABLE, 'cleared', ['name' => 'Cleared in workspace', 'native_date' => '2026-05-10']);
        $this->add(self::ITEM_TABLE, 'late', ['name' => 'Late', 'native_date' => '2026-10-10']);

        $livePage1 = $this->renderList(self::SECOND_STORAGE, self::listQuery('tt_content', 'compact', [], ['pointer' => ['tt_content' => 1]]));
        self::assertSame([$first, $second], $livePage1->uids('tt_content'), 'Fixture check: LIVE order is first, second, third.');

        $this->switchWorkspace(self::WORKSPACE);
        $this->modifyRecord('tt_content', $this->uid('tt_content', 'same-3'), ['header' => 'Same title']);
        $this->modifyRecord('tt_content', $third, ['header' => 'Third moved to top']);
        $this->connection('tt_content')->update('tt_content', ['sorting' => 10], ['t3ver_oid' => $third, 't3ver_wsid' => self::WORKSPACE]);
        $this->modifyRecord(self::ITEM_TABLE, $cleared, ['native_date' => null]);

        // Deterministic tie-breaking.
        $headerSorting = ['sortingMode' => ['tt_content' => 'field'], 'sort' => ['tt_content' => ['field' => 'header', 'direction' => 'asc']]];
        $seen = [];
        foreach ([1, 2, 3] as $page) {
            $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', 'compact', ['title' => 'same'], $headerSorting + ['pointer' => ['tt_content' => $page]]));
            self::assertSame(5, $list->headingCount('tt_content'));
            $seen = array_merge($seen, $list->uids('tt_content'));
        }
        self::assertSame(
            array_map(fn(int $i): int => $this->uid('tt_content', 'same-' . $i), range(1, 5)),
            $seen,
            'Equal sort values must break ties deterministically by shownUid across pages.',
        );

        // Overlaid sortby values move "third" to the top.
        $wsPage1 = $this->renderList(self::SECOND_STORAGE, self::listQuery('tt_content', 'compact', [], ['pointer' => ['tt_content' => 1]]));
        $wsPage2 = $this->renderList(self::SECOND_STORAGE, self::listQuery('tt_content', 'compact', [], ['pointer' => ['tt_content' => 2]]));
        self::assertSame([$third, $first], $wsPage1->uids('tt_content'));
        self::assertSame([$second], $wsPage2->uids('tt_content'));

        // Cleared nullable field must not fall back to live value during sorting.
        $this->setPageTsConfig(self::STORAGE, 'mod.web_list.viewMode.itemsPerPage = 50');
        $dateSorting = ['sortingMode' => [self::ITEM_TABLE => 'field'], 'sort' => [self::ITEM_TABLE => ['field' => 'native_date', 'direction' => 'asc']]];
        $dateList = $this->renderList(self::STORAGE, self::listQuery(self::ITEM_TABLE, 'compact', [], $dateSorting));
        $expectedDateOrder = $this->databasePlatformName() === 'PostgreSQL'
            ? [$this->uid(self::ITEM_TABLE, 'early'), $this->uid(self::ITEM_TABLE, 'late'), $this->uid(self::ITEM_TABLE, 'cleared')]
            : [$this->uid(self::ITEM_TABLE, 'cleared'), $this->uid(self::ITEM_TABLE, 'early'), $this->uid(self::ITEM_TABLE, 'late')];
        self::assertSame($expectedDateOrder, $dateList->uids(self::ITEM_TABLE));
    }

    #[Test]
    public function workspaceUidFilterViewResolutionFallbacksAndNonVersionedTablesWork(): void
    {
        $filter = $this->seedStates('text');
        $this->add('tt_content', 'onDeletedPage', ['header' => 'Record on a page deleted in the workspace', 'CType' => 'text'], self::SUB_STORAGE);
        $this->add(self::PLAIN_TABLE, 'visible', ['title' => 'Needle visible', 'hidden' => 0]);
        $this->add(self::PLAIN_TABLE, 'hidden', ['title' => 'Needle hidden', 'hidden' => 1]);
        $this->add(self::PLAIN_TABLE, 'other', ['title' => 'Other', 'hidden' => 0]);

        $this->switchWorkspace(self::WORKSPACE);

        // 1. View resolved from user preference (no displayMode in URL) still evaluates workspace row.
        $this->backendUser()->uc['records_view_mode_table'] = ['tt_content' => 'compact'];
        $fromPref = $this->renderList(self::STORAGE, ['table' => 'tt_content', 'filters' => '1', 'recordFilters' => ['tt_content' => $filter]]);
        self::assertGreaterThan(0, $fromPref->count('.recordlist-compactview-container'));
        $this->assertListedAndCounted(self::EXPECTED_IN_WORKSPACE, $fromPref, 'tt_content');
        unset($this->backendUser()->uc['records_view_mode_table']);

        // 2. View resolved from Page TSconfig default (no displayMode in URL) for both filters and searchTerm.
        $this->setPageTsConfig(self::STORAGE, "mod.web_list.viewMode.default = compact\nmod.web_list.filters.table.tt_content {\n fields = title,id\n id.type = text\n id.field = uid\n}");
        $fromTs = $this->renderList(self::STORAGE, ['table' => 'tt_content', 'filters' => '1', 'recordFilters' => ['tt_content' => $filter]]);
        self::assertGreaterThan(0, $fromTs->count('.recordlist-compactview-container'));
        $this->assertListedAndCounted(self::EXPECTED_IN_WORKSPACE, $fromTs, 'tt_content');

        $searchFromTs = $this->renderList(self::STORAGE, ['table' => 'tt_content', 'searchTerm' => 'needle']);
        self::assertGreaterThan(0, $searchFromTs->count('.recordlist-compactview-container'));
        $this->assertListedAndCounted(self::EXPECTED_IN_WORKSPACE, $searchFromTs, 'tt_content');

        // 3. UID filter in workspace matches shownUid and rejects physical versionUid.
        $editedUid = $this->uid('tt_content', 'changed-to-match');
        $versionRow = $this->rawRows('tt_content', 't3ver_wsid = ' . self::WORKSPACE . ' AND t3ver_oid = ' . $editedUid)[0] ?? [];
        $versionUid = is_numeric($versionRow['uid'] ?? null) ? (int)$versionRow['uid'] : 0;
        self::assertGreaterThan(0, $versionUid);
        self::assertNotSame($editedUid, $versionUid);
        foreach (['list', 'compact'] as $viewMode) {
            $byLive = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['id' => (string)$editedUid]));
            $this->assertListedAndCounted(['changed-to-match'], $byLive, 'tt_content', $viewMode);
            $byVersion = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['id' => (string)$versionUid]));
            $this->assertListedAndCounted([], $byVersion, 'tt_content', 'Physical version uid must not match (' . $viewMode . ').');
        }

        // 4. Disallowed requested view falls back to classic List and still applies the filter.
        unset($this->backendUser()->uc['records_view_mode'], $this->backendUser()->uc['records_view_mode_table']);
        $this->setPageTsConfig(self::STORAGE, 'mod.web_list.viewMode.allowed = list,compact');
        $fallback = $this->renderList(self::STORAGE, self::listQuery('tt_content', 'grid', $filter));
        self::assertGreaterThan(0, $fallback->count('tr.t3js-entity'), 'Fixture check: classic List View is rendered.');
        $this->assertListedAndCounted(self::EXPECTED_IN_WORKSPACE, $fallback, 'tt_content');

        // 5. Page deleted in workspace is handed to classic List view instead of rendering empty.
        $this->deleteRecord('pages', self::SUB_STORAGE);
        $deletedPage = $this->renderList(self::SUB_STORAGE, ['table' => 'tt_content', 'displayMode' => 'compact']);
        self::assertStringContainsString('Record on a page deleted in the workspace', $deletedPage->html);

        // 6. Table without workspace support is filtered identically to LIVE.
        foreach (['list', 'compact'] as $viewMode) {
            $plain = $this->renderList(self::STORAGE, self::listQuery(self::PLAIN_TABLE, $viewMode, ['title' => 'needle', 'hidden' => '0']));
            $this->assertListedAndCounted(['visible'], $plain, self::PLAIN_TABLE, $viewMode);
        }
    }

    /**
     * Builds the matrix described in the class comment for one property and
     * returns the filter values that select the "match" side. Ends in LIVE.
     *
     * @return array<string, mixed>
     */
    private function seedStates(string $property, string $additionalTsConfig = ''): array
    {
        $this->setPageTsConfig(self::STORAGE, implode("\n", [
            'mod.web_list.filters.table.tt_content {',
            ' fields = title,dateRange,hidden,categories,layout',
            ' layout.type = select',
            ' layout.field = header_layout',
            '}',
            $additionalTsConfig,
        ]));
        $this->category = $this->add('sys_category', 'category', ['title' => 'Category']);
        $this->add('sys_category', 'unrelated', ['title' => 'Unrelated category']);

        $match = fn(string $label): array => $this->fields($property, $label, true);
        $miss = fn(string $label): array => $this->fields($property, $label, false);

        foreach (['unchanged-match', 'changed-to-miss', 'deleted-match', 'moved-away-match'] as $label) {
            $this->add('tt_content', $label, $match($label));
        }
        foreach (['unchanged-miss', 'changed-to-match', 'other-ws-to-match'] as $label) {
            $this->add('tt_content', $label, $miss($label));
        }
        $this->add('tt_content', 'moved-in-match', $match('moved-in-match'), self::SECOND_STORAGE);

        $this->switchWorkspace(self::WORKSPACE);
        $this->modifyRecord('tt_content', $this->uid('tt_content', 'changed-to-match'), $match('changed-to-match'));
        $this->modifyRecord('tt_content', $this->uid('tt_content', 'changed-to-miss'), $miss('changed-to-miss'));
        $this->deleteRecord('tt_content', $this->uid('tt_content', 'deleted-match'));
        $this->moveRecord('tt_content', $this->uid('tt_content', 'moved-away-match'), self::SECOND_STORAGE);
        $this->moveRecord('tt_content', $this->uid('tt_content', 'moved-in-match'), self::STORAGE);
        $this->add('tt_content', 'new-match', $match('new-match'));
        $this->add('tt_content', 'new-miss', $miss('new-miss'));

        $this->switchWorkspace(self::OTHER_WORKSPACE);
        $this->modifyRecord('tt_content', $this->uid('tt_content', 'other-ws-to-match'), $match('other-ws-to-match'));
        $this->add('tt_content', 'other-ws-new-match', $match('other-ws-new-match'));

        $this->switchWorkspace(self::LIVE);

        return match ($property) {
            'text' => ['title' => 'needle'],
            'boolean' => ['hidden' => '1'],
            'dateRange' => ['dateRange' => ['from' => '2026-05-01', 'to' => '2026-05-31']],
            'select' => ['layout' => '2'],
            'category' => ['categories' => (string)$this->category],
            default => throw new \InvalidArgumentException('Unknown property ' . $property, 1765100001),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function fields(string $property, string $label, bool $match): array
    {
        $fields = ['CType' => 'text', 'header' => ($match ? 'Needle ' : 'Plain ') . $label];
        if ($property === 'text') {
            return $fields;
        }
        $fields['header'] = 'Record ' . $label;

        return $fields + match ($property) {
            'boolean' => ['hidden' => $match ? 1 : 0],
            'dateRange' => ['date' => $match ? '2026-05-10 00:00:00' : '2026-07-01 00:00:00'],
            'select' => ['header_layout' => $match ? '2' : '0'],
            'category' => ['categories' => $match ? (string)$this->category : ''],
            default => throw new \InvalidArgumentException('Unknown property ' . $property, 1765100002),
        };
    }
}
