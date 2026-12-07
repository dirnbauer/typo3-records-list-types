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
 * satisfies it. Versions of other workspaces never matter.
 *
 * Every test works on the same matrix of record states. For one filterable
 * property each record either matches or misses the filter in LIVE, and is
 * then changed, deleted, moved or created in the workspace:
 *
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

    // ------------------------------------------------------------------
    // Alternative views with displayMode in the URL (the supported path)
    // ------------------------------------------------------------------

    #[Test]
    #[DataProvider('propertiesInAlternativeViews')]
    public function filterIsEvaluatedAgainstTheWorkspaceRow(string $property, string $viewMode): void
    {
        $filter = $this->seedStates($property);
        $this->switchWorkspace(self::WORKSPACE);

        $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, $filter));

        $this->assertListedAndCounted(self::EXPECTED_IN_WORKSPACE, $list, 'tt_content');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function propertiesInAlternativeViews(): iterable
    {
        foreach (['text', 'boolean', 'dateRange', 'select'] as $property) {
            foreach (['grid', 'compact', 'teaser'] as $viewMode) {
                yield $property . ' in ' . $viewMode => [$property, $viewMode];
            }
        }
    }

    #[Test]
    #[DataProvider('alternativeViewModes')]
    public function categoryFilterIsEvaluatedAgainstTheRelationsOfTheWorkspaceVersion(string $viewMode): void
    {
        $filter = $this->seedStates('category');
        $this->switchWorkspace(self::WORKSPACE);

        $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, $filter));

        $this->assertListed(
            self::EXPECTED_IN_WORKSPACE,
            $list,
            'tt_content',
            '"changed-to-miss" lost the category in the workspace and must not be listed.',
        );
    }

    #[Test]
    #[DataProvider('alternativeViewModes')]
    public function categoryFilterFindsRelationsThatOnlyExistInTheWorkspace(string $viewMode): void
    {
        $filter = $this->seedStates('category');
        $this->switchWorkspace(self::WORKSPACE);

        $listed = $this->listed($this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, $filter)), 'tt_content');

        foreach (['changed-to-match', 'new-match', 'moved-in-match', 'deleted-match', 'unchanged-match'] as $label) {
            self::assertContains($label, $listed);
        }
        foreach (['unchanged-miss', 'new-miss', 'other-ws-to-match', 'other-ws-new-match', 'moved-away-match'] as $label) {
            self::assertNotContains($label, $listed);
        }
    }

    /**
     * The storage shape H1 rests on, read back from the database after
     * DataHandler created the versions.
     */
    #[Test]
    public function workspaceVersionsCarryTheirOwnCategoryRelations(): void
    {
        $this->seedStates('category');

        $relations = [];
        foreach (['changed-to-match', 'changed-to-miss', 'deleted-match', 'moved-in-match', 'new-match'] as $label) {
            $liveUid = $this->uid('tt_content', $label);
            $version = $this->rawRows('tt_content', 't3ver_wsid = ' . self::WORKSPACE . ' AND (t3ver_oid = ' . $liveUid . ' OR uid = ' . $liveUid . ')')[0] ?? [];
            $versionUid = is_numeric($version['uid'] ?? null) ? (int)$version['uid'] : 0;
            self::assertGreaterThan(0, $versionUid, 'No workspace row found for ' . $label);
            $relations[$label] = [
                'state' => is_numeric($version['t3ver_state'] ?? null) ? (int)$version['t3ver_state'] : null,
                'live row has category' => $versionUid !== $liveUid && $this->hasCategoryRelation($liveUid),
                'workspace row has category' => $this->hasCategoryRelation($versionUid),
            ];
        }

        self::assertSame([
            'changed-to-match' => ['state' => 0, 'live row has category' => false, 'workspace row has category' => true],
            'changed-to-miss' => ['state' => 0, 'live row has category' => true, 'workspace row has category' => false],
            'deleted-match' => ['state' => 2, 'live row has category' => true, 'workspace row has category' => true],
            'moved-in-match' => ['state' => 4, 'live row has category' => true, 'workspace row has category' => true],
            'new-match' => ['state' => 1, 'live row has category' => false, 'workspace row has category' => true],
        ], $relations);
    }

    #[Test]
    #[DataProvider('alternativeViewModes')]
    public function pageDeletedInTheWorkspaceIsShownByTheListView(string $viewMode): void
    {
        $this->add('tt_content', 'onDeletedPage', [
            'header' => 'Record on a page deleted in the workspace', 'CType' => 'text',
        ], self::SUB_STORAGE);
        $this->switchWorkspace(self::WORKSPACE);
        $this->deleteRecord('pages', self::SUB_STORAGE);

        $list = $this->renderList(self::SUB_STORAGE, ['table' => 'tt_content', 'displayMode' => $viewMode]);

        self::assertStringContainsString(
            'Record on a page deleted in the workspace',
            $list->html,
            'A page deleted in the workspace is handed to core\'s List view instead of an empty module.',
        );
    }

    #[Test]
    #[DataProvider('allPropertiesInAlternativeViews')]
    public function filterValuesOfOtherWorkspacesNeverMatter(string $property, string $viewMode): void
    {
        $filter = $this->seedStates($property);
        $this->switchWorkspace(self::WORKSPACE);

        $listed = $this->listed($this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, $filter)), 'tt_content');

        self::assertNotContains('other-ws-to-match', $listed, 'A value that only exists in workspace 2 must not match in workspace 1.');
        self::assertNotContains('other-ws-new-match', $listed, 'A record created in workspace 2 does not exist in workspace 1.');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function allPropertiesInAlternativeViews(): iterable
    {
        foreach (['text', 'boolean', 'dateRange', 'select', 'category'] as $property) {
            foreach (['grid', 'compact', 'teaser'] as $viewMode) {
                yield $property . ' in ' . $viewMode => [$property, $viewMode];
            }
        }
    }

    #[Test]
    #[DataProvider('allPropertiesInAllViews')]
    public function workspaceVersionsNeverInfluenceTheLiveList(string $property, string $viewMode): void
    {
        $filter = $this->seedStates($property);

        $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, $filter));

        $this->assertListedAndCounted(self::EXPECTED_IN_LIVE, $list, 'tt_content');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function allPropertiesInAllViews(): iterable
    {
        foreach (['text', 'boolean', 'dateRange', 'select', 'category'] as $property) {
            foreach (['list', 'grid', 'compact', 'teaser'] as $viewMode) {
                yield $property . ' in ' . $viewMode => [$property, $viewMode];
            }
        }
    }

    #[Test]
    #[DataProvider('alternativeViewModes')]
    public function unfilteredWorkspaceListShowsEveryRecordOfThePageOnce(string $viewMode): void
    {
        $this->seedStates('text');
        $this->switchWorkspace(self::WORKSPACE);

        $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode));

        $this->assertListed(self::ALL_IN_WORKSPACE, $list, 'tt_content');
    }

    #[Test]
    #[DataProvider('alternativeViewModes')]
    public function unfilteredWorkspaceListCountsTheRecordsItShows(string $viewMode): void
    {
        $this->seedStates('text');
        $this->switchWorkspace(self::WORKSPACE);

        $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode));

        self::assertSame(
            count($list->uids('tt_content')),
            $list->headingCount('tt_content'),
            'Records shown: ' . count($list->uids('tt_content')) . '. The heading also counts "moved-away-match".',
        );
    }

    #[Test]
    #[DataProvider('alternativeViewModes')]
    public function filteredWorkspaceListIsPaginatedOverTheMatchingWorkspaceRows(string $viewMode): void
    {
        $filter = $this->seedStates('text', 'mod.web_list.viewMode.itemsPerPage = 2');
        $this->switchWorkspace(self::WORKSPACE);
        $sorting = ['sortingMode' => ['tt_content' => 'field'], 'sort' => ['tt_content' => ['field' => 'header', 'direction' => 'asc']]];

        $pages = [];
        foreach ([1, 2, 3] as $page) {
            $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, $filter, $sorting + ['pointer' => ['tt_content' => $page]]));
            self::assertSame(5, $list->headingCount('tt_content'), 'Page ' . $page . ' reports the number of matching workspace rows.');
            $pages[$page] = $this->listed($list, 'tt_content');
        }

        // Sorted by the header shown in the workspace: "Needle <label>".
        self::assertSame([
            1 => ['changed-to-match', 'deleted-match'],
            2 => ['moved-in-match', 'new-match'],
            3 => ['unchanged-match'],
        ], $pages);
    }

    #[Test]
    #[DataProvider('alternativeViewModes')]
    public function filterWithoutMatchInTheWorkspaceShowsTheFilteredEmptyState(string $viewMode): void
    {
        $this->seedStates('text');
        $this->switchWorkspace(self::WORKSPACE);

        $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['title' => 'matches nothing']));

        $this->assertListedAndCounted([], $list, 'tt_content');
        self::assertSame('No records match the current filters.', $list->emptyMessage());
        self::assertTrue($list->hasFilterPanel());
    }

    #[Test]
    #[DataProvider('alternativeViewModes')]
    public function severalFiltersAreCombinedWithAndInTheWorkspace(string $viewMode): void
    {
        $this->seedStates('text');
        $this->switchWorkspace(self::WORKSPACE);
        $this->modifyRecord('tt_content', $this->uid('tt_content', 'changed-to-match'), ['hidden' => 1]);
        $this->modifyRecord('tt_content', $this->uid('tt_content', 'new-match'), ['hidden' => 1]);
        $this->modifyRecord('tt_content', $this->uid('tt_content', 'new-miss'), ['hidden' => 1]);

        $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['title' => 'needle', 'hidden' => '1']));

        $this->assertListedAndCounted(['changed-to-match', 'new-match'], $list, 'tt_content');
    }

    /**
     * LIVE and workspace evaluate text filters with the same SQL semantics.
     * SQLite folds ASCII only, so on SQLite both agree; MariaDB, MySQL and
     * PostgreSQL also find "Ärger im Büro" by "ärger".
     */
    #[Test]
    public function textFilterOnNonAsciiTextGivesTheSameResultInLiveAndWorkspace(): void
    {
        $this->add('tt_content', 'umlaut', ['header' => 'Ärger im Büro', 'CType' => 'text']);
        $this->add('tt_content', 'other', ['header' => 'Nothing special', 'CType' => 'text']);

        $results = [];
        foreach (['ärger', 'arger'] as $term) {
            foreach (['LIVE' => self::LIVE, 'workspace' => self::WORKSPACE] as $name => $workspace) {
                $this->switchWorkspace($workspace);
                $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', 'compact', ['title' => $term]));
                $results[$term][$name] = $this->listed($list, 'tt_content');
            }
        }

        self::assertSame(
            $results['ärger']['LIVE'],
            $results['ärger']['workspace'],
            'LIVE and workspace must agree on "ärger" on ' . $this->databasePlatformName(),
        );
        self::assertSame(
            $results['arger']['LIVE'],
            $results['arger']['workspace'],
            'LIVE and workspace must agree on "arger" on ' . $this->databasePlatformName(),
        );
        if ($this->databasePlatformName() !== 'SQLite') {
            self::assertSame(['umlaut'], $results['ärger']['LIVE'], 'LIVE finds "Ärger im Büro" by "ärger" on ' . $this->databasePlatformName());
            self::assertSame(['umlaut'], $results['ärger']['workspace'], 'The workspace finds "Ärger im Büro" by "ärger" on ' . $this->databasePlatformName());
        }
    }

    #[Test]
    public function workspaceSortingWithEqualValuesPaginatesDeterministically(): void
    {
        $this->setPageTsConfig(self::STORAGE, 'mod.web_list.viewMode.itemsPerPage = 2');
        foreach (range(1, 5) as $index) {
            $this->add('tt_content', 'same-' . $index, ['header' => 'Same title', 'CType' => 'text']);
        }
        $this->switchWorkspace(self::WORKSPACE);
        $this->modifyRecord('tt_content', $this->uid('tt_content', 'same-3'), ['header' => 'Same title']);

        $sorting = ['sortingMode' => ['tt_content' => 'field'], 'sort' => ['tt_content' => ['field' => 'header', 'direction' => 'asc']]];
        $seen = [];
        foreach ([1, 2, 3] as $page) {
            $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', 'compact', ['title' => 'same'], $sorting + ['pointer' => ['tt_content' => $page]]));
            self::assertSame(5, $list->headingCount('tt_content'));
            $seen = array_merge($seen, $list->uids('tt_content'));
        }

        self::assertSame(
            [
                $this->uid('tt_content', 'same-1'),
                $this->uid('tt_content', 'same-2'),
                $this->uid('tt_content', 'same-3'),
                $this->uid('tt_content', 'same-4'),
                $this->uid('tt_content', 'same-5'),
            ],
            $seen,
            'Equal sort values must break ties deterministically by shownUid across pages.',
        );
    }

    #[Test]
    public function workspaceSortingRespectsClearedNullableFieldInVersion(): void
    {
        $this->add(self::ITEM_TABLE, 'early', ['name' => 'Early', 'native_date' => '2026-01-10']);
        $cleared = $this->add(self::ITEM_TABLE, 'cleared', ['name' => 'Cleared in workspace', 'native_date' => '2026-05-10']);
        $this->add(self::ITEM_TABLE, 'late', ['name' => 'Late', 'native_date' => '2026-10-10']);

        $this->switchWorkspace(self::WORKSPACE);
        $this->modifyRecord(self::ITEM_TABLE, $cleared, ['native_date' => null]);

        $sorting = ['sortingMode' => [self::ITEM_TABLE => 'field'], 'sort' => [self::ITEM_TABLE => ['field' => 'native_date', 'direction' => 'asc']]];
        $list = $this->renderList(self::STORAGE, self::listQuery(self::ITEM_TABLE, 'compact', [], $sorting));

        $order = $list->uids(self::ITEM_TABLE);
        $earlyUid = $this->uid(self::ITEM_TABLE, 'early');
        $clearedUid = $this->uid(self::ITEM_TABLE, 'cleared');
        $lateUid = $this->uid(self::ITEM_TABLE, 'late');

        // SQLite/MariaDB/MySQL sort NULL first in ASC; PostgreSQL sorts NULL last in ASC.
        // In every database, clearing native_date to NULL must move the record out of its
        // live middle position between early and late (COALESCE would have left it in the middle).
        $expected = $this->databasePlatformName() === 'PostgreSQL'
            ? [$earlyUid, $lateUid, $clearedUid]
            : [$clearedUid, $earlyUid, $lateUid];
        self::assertSame($expected, $order, 'Clearing a nullable field to NULL in a workspace must not fall back to the live value during sorting.');
    }

    #[Test]
    public function workspaceDefaultSortingUsesOverlaidSortbyValues(): void
    {
        $this->setPageTsConfig(self::STORAGE, 'mod.web_list.viewMode.itemsPerPage = 2');
        $first = $this->add('tt_content', 'first', ['header' => 'First', 'CType' => 'text']);
        $second = $this->add('tt_content', 'second', ['header' => 'Second', 'CType' => 'text']);
        $third = $this->add('tt_content', 'third', ['header' => 'Third', 'CType' => 'text']);
        // Set explicit deterministic live sorting values (DataHandler prepends new records).
        $this->connection('tt_content')->update('tt_content', ['sorting' => 100], ['uid' => $first]);
        $this->connection('tt_content')->update('tt_content', ['sorting' => 200], ['uid' => $second]);
        $this->connection('tt_content')->update('tt_content', ['sorting' => 300], ['uid' => $third]);

        $livePage1 = $this->renderList(self::STORAGE, self::listQuery('tt_content', 'compact', [], ['pointer' => ['tt_content' => 1]]));
        self::assertSame([$first, $second], $livePage1->uids('tt_content'), 'Fixture check: LIVE order is first, second, third.');

        $this->switchWorkspace(self::WORKSPACE);
        // Move "third" to the top in the workspace (creates a workspace version with the smallest sorting value).
        $this->modifyRecord('tt_content', $third, ['header' => 'Third moved to top']);
        $this->connection('tt_content')->update('tt_content', ['sorting' => 10], ['t3ver_oid' => $third, 't3ver_wsid' => self::WORKSPACE]);

        $page1 = $this->renderList(self::STORAGE, self::listQuery('tt_content', 'compact', [], ['pointer' => ['tt_content' => 1]]));
        $page2 = $this->renderList(self::STORAGE, self::listQuery('tt_content', 'compact', [], ['pointer' => ['tt_content' => 2]]));

        self::assertSame([$third, $first], $page1->uids('tt_content'));
        self::assertSame([$second], $page2->uids('tt_content'));
    }

    #[Test]
    #[DataProvider('viewModes')]
    public function uidFilterInWorkspaceMatchesShownUidAndNotPhysicalVersionUid(string $viewMode): void
    {
        $this->setPageTsConfig(self::STORAGE, "mod.web_list.filters.table.tt_content {\n fields = id\n id.type = text\n id.field = uid\n}");
        $liveUid = $this->add('tt_content', 'edited', ['header' => 'Live record', 'CType' => 'text']);
        $this->switchWorkspace(self::WORKSPACE);
        $this->modifyRecord('tt_content', $liveUid, ['header' => 'Workspace edited record']);

        $versionRow = $this->rawRows('tt_content', 't3ver_wsid = ' . self::WORKSPACE . ' AND t3ver_oid = ' . $liveUid)[0] ?? [];
        $versionUid = is_numeric($versionRow['uid'] ?? null) ? (int)$versionRow['uid'] : 0;
        self::assertGreaterThan(0, $versionUid);
        self::assertNotSame($liveUid, $versionUid);

        $byLiveUid = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['id' => (string)$liveUid]));
        $this->assertListedAndCounted(['edited'], $byLiveUid, 'tt_content');

        $byVersionUid = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['id' => (string)$versionUid]));
        $this->assertListedAndCounted([], $byVersionUid, 'tt_content', 'Filtering by the physical version uid must not match the record.');
    }

    // ------------------------------------------------------------------
    // H2: the deferral is keyed on the URL, not on the resolved view
    // ------------------------------------------------------------------

    #[Test]
    #[DataProvider('viewSourcesWithoutDisplayModeInTheUrl')]
    public function filterIsEvaluatedAgainstTheWorkspaceRowWhenTheViewIsNotNamedInTheUrl(string $property, string $viewSource): void
    {
        $filter = $this->seedStates($property, $viewSource === 'tsconfig' ? 'mod.web_list.viewMode.default = compact' : '');
        if ($viewSource === 'preference') {
            $this->backendUser()->uc['records_view_mode_table'] = ['tt_content' => 'compact'];
        }
        $this->switchWorkspace(self::WORKSPACE);

        $list = $this->renderList(self::STORAGE, ['table' => 'tt_content', 'filters' => '1', 'recordFilters' => ['tt_content' => $filter]]);

        self::assertGreaterThan(0, $list->count('.recordlist-compactview-container'), 'Fixture check: the compact view is rendered without displayMode in the URL.');
        $this->assertListed(
            self::EXPECTED_IN_WORKSPACE,
            $list,
            'tt_content',
            '"changed-to-match" matches only through its workspace version and is lost before the overlay.',
        );
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function viewSourcesWithoutDisplayModeInTheUrl(): iterable
    {
        foreach (['text', 'boolean', 'dateRange', 'select'] as $property) {
            yield $property . ', view from user preference' => [$property, 'preference'];
            yield $property . ', view from Page TSconfig default' => [$property, 'tsconfig'];
        }
    }

    /**
     * Counterpart of H2 for the search box: the search term is not applied by
     * the listener, the controller decides on its own to evaluate it after
     * the overlay, so the missing displayMode does no harm.
     */
    #[Test]
    public function searchTermIsEvaluatedAgainstTheWorkspaceRowWhenTheViewIsNotNamedInTheUrl(): void
    {
        $this->seedStates('text', 'mod.web_list.viewMode.default = compact');
        $this->switchWorkspace(self::WORKSPACE);

        $list = $this->renderList(self::STORAGE, ['table' => 'tt_content', 'searchTerm' => 'needle']);

        self::assertGreaterThan(0, $list->count('.recordlist-compactview-container'));
        $this->assertListedAndCounted(self::EXPECTED_IN_WORKSPACE, $list, 'tt_content');
    }

    #[Test]
    public function filterStillNarrowsTheListWhenTheRequestedViewIsNotAllowedOnThePage(): void
    {
        $filter = $this->seedStates('text', 'mod.web_list.viewMode.allowed = list,compact');
        $this->switchWorkspace(self::WORKSPACE);

        $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', 'grid', $filter));

        self::assertGreaterThan(0, $list->count('tr.t3js-entity'), 'Fixture check: the classic List View is rendered.');
        self::assertNotContains(
            'unchanged-miss',
            $this->listed($list, 'tt_content'),
            'The filter "title = needle" is shown as active but the list is not narrowed at all; listed: '
            . implode(', ', $this->listed($list, 'tt_content')),
        );
    }

    // ------------------------------------------------------------------
    // H5: classic List View inside a workspace
    // ------------------------------------------------------------------

    #[Test]
    #[DataProvider('allProperties')]
    public function classicListViewEvaluatesTheFilterAgainstTheWorkspaceRow(string $property): void
    {
        $filter = $this->seedStates($property);
        $this->switchWorkspace(self::WORKSPACE);

        $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', 'list', $filter));

        $this->assertListed(self::EXPECTED_IN_WORKSPACE, $list, 'tt_content');
    }

    /**
     * The classic List View evaluates filters against workspace-overlaid rows
     * via SQL and excludes moved-away live rows from the filtered count.
     */
    #[Test]
    #[DataProvider('allProperties')]
    public function classicListViewFiltersTheLiveRowsAndOverlaysAfterwards(string $property): void
    {
        $filter = $this->seedStates($property);
        $this->switchWorkspace(self::WORKSPACE);

        $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', 'list', $filter));

        $this->assertListedAndCounted(
            self::EXPECTED_IN_WORKSPACE,
            $list,
            'tt_content',
            'The classic List View filters and counts by what the workspace shows.',
        );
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

    // ------------------------------------------------------------------
    // Tables without workspace support
    // ------------------------------------------------------------------

    #[Test]
    #[DataProvider('viewModes')]
    public function tableWithoutWorkspaceSupportIsFilteredLikeInLive(string $viewMode): void
    {
        $this->add(self::PLAIN_TABLE, 'visible', ['title' => 'Needle visible', 'hidden' => 0]);
        $this->add(self::PLAIN_TABLE, 'hidden', ['title' => 'Needle hidden', 'hidden' => 1]);
        $this->add(self::PLAIN_TABLE, 'other', ['title' => 'Other', 'hidden' => 0]);
        $this->switchWorkspace(self::WORKSPACE);

        $list = $this->renderList(self::STORAGE, self::listQuery(self::PLAIN_TABLE, $viewMode, ['title' => 'needle', 'hidden' => '0']));

        $this->assertListedAndCounted(['visible'], $list, self::PLAIN_TABLE);
    }

    // ------------------------------------------------------------------
    // Fixtures
    // ------------------------------------------------------------------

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
     * Field values that make a content element match or miss the filter on
     * the given property. The header always ends with the label.
     *
     * @return array<string, mixed>
     */
    private function fields(string $property, string $label, bool $match): array
    {
        $fields = ['CType' => 'text', 'header' => ($match ? 'Needle ' : 'Plain ') . $label];
        if ($property === 'text') {
            return $fields;
        }
        // Keep the header neutral so that only the property under test differs.
        $fields['header'] = 'Record ' . $label;

        return $fields + match ($property) {
            'boolean' => ['hidden' => $match ? 1 : 0],
            'dateRange' => ['date' => $match ? '2026-05-10 00:00:00' : '2026-07-01 00:00:00'],
            'select' => ['header_layout' => $match ? '2' : '0'],
            'category' => ['categories' => $match ? (string)$this->category : ''],
            default => throw new \InvalidArgumentException('Unknown property ' . $property, 1765100002),
        };
    }

    private function hasCategoryRelation(int $recordUid): bool
    {
        return $this->connection('sys_category_record_mm')->count('*', 'sys_category_record_mm', [
            'uid_local' => $this->category,
            'uid_foreign' => $recordUid,
            'tablenames' => 'tt_content',
            'fieldname' => 'categories',
        ]) > 0;
    }
}
