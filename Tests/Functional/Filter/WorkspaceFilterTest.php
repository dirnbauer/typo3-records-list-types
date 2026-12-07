<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Tests\Functional\Filter;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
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

    /**
     * H1, confirmed. DataHandler gives every workspace version its own
     * sys_category_record_mm rows (uid_foreign = version uid) and leaves the
     * rows of the live record untouched; see
     * workspaceVersionsCarryTheirOwnCategoryRelations(). rowMatchesCategoryFilter()
     * accepts a match on the live uid OR on _ORIG_uid
     * (Classes/Service/RecordFilterQueryService.php:454-464 with
     * getWorkspaceRelationRecordUids() at 657-668), so a record whose category
     * was removed in the workspace still matches through the relation of its
     * live row.
     */
    #[Test]
    #[Group('filter-defect')]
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

    /**
     * New finding, not caused by the filters but visible next to them. Without
     * a filter or search term the count is a SQL COUNT(*) over the rows the
     * WorkspaceRestriction selects
     * (Classes/Controller/RecordListController.php:1040-1044). That includes
     * the live row of a record that was moved to another page in the
     * workspace and is not shown here. Core's classic List View counts the
     * same way. With a filter the count is taken after the overlay and is
     * right, so the number in the heading can go up when a filter that
     * matches everything is removed.
     */
    #[Test]
    #[Group('filter-defect')]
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
     * H10, confirmed. The same text filter is evaluated by the database in
     * LIVE (LOWER(...) LIKE LOWER(...), Classes/Service/RecordFilterQueryService.php:225-229)
     * and by PHP in a workspace (mb_strtolower() and str_contains(), lines
     * 348-357). The record below has no workspace version, so both must agree.
     *
     * - SQLite folds ASCII only: "ärger" finds "Ärger" in the workspace but
     *   not in LIVE.
     * - MySQL/MariaDB compare with an accent-insensitive collation: "arger"
     *   finds "Ärger" in LIVE but not in the workspace.
     * - PostgreSQL with a UTF-8 locale agrees with PHP; there the test passes.
     */
    #[Test]
    #[Group('filter-defect')]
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
            ['ärger' => ['umlaut'], 'arger' => $results['arger']['workspace']],
            ['ärger' => $results['ärger']['LIVE'], 'arger' => $results['arger']['LIVE']],
            'LIVE must find "Ärger im Büro" by "ärger" and must agree with the workspace on "arger". Results on '
            . $this->databasePlatformName() . ': ' . json_encode($results, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        );
        self::assertSame(['umlaut'], $results['ärger']['workspace'], 'The workspace finds "Ärger im Büro" by "ärger".');
    }

    // ------------------------------------------------------------------
    // H2: the deferral is keyed on the URL, not on the resolved view
    // ------------------------------------------------------------------

    /**
     * H2, confirmed. RecordFilterQueryListener decides from the "displayMode"
     * request parameter whether the filters are deferred until after the
     * workspace overlay (Classes/EventListener/RecordFilterQueryListener.php:28-35).
     * When the active view comes from the user preference or from the Page
     * TSconfig default, the URL carries no displayMode: the listener applies
     * the filters in SQL against the raw rows and marks the QueryBuilder in
     * the WeakMap (Classes/Service/RecordFilterQueryService.php:53 and 72), so
     * the controller's own, deferred call in getRecordsUsingDbList()
     * (Classes/Controller/RecordListController.php:953) is a no-op. The
     * overlaid rows are then filtered a second time in PHP. A record that
     * matches only through its workspace version never survives the SQL step.
     */
    #[Test]
    #[Group('filter-defect')]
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

    /**
     * H2, mirrored. A displayMode that is not allowed on the page makes the
     * controller fall back to the classic List View
     * (Classes/Controller/RecordListController.php:213), but the listener still
     * sees a non-list displayMode, defers every active filter and adds nothing
     * to the query (Classes/Service/RecordFilterQueryService.php:78-80). Nothing
     * evaluates the deferred filters in the List View, so the list is
     * unfiltered while the panel shows the filter as active.
     */
    #[Test]
    #[Group('filter-defect')]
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

    /**
     * H5, confirmed. In the classic List View the listener never defers
     * (displayMode is "list" or missing), so every filter is SQL against the
     * rows the WorkspaceRestriction selects: live rows, new workspace rows and
     * move pointers. The overlay happens afterwards in core. The result:
     *
     * - changed-to-match is missing (its live row does not match);
     * - changed-to-miss is listed, showing its non-matching workspace values;
     * - deleted, new and moved-in records are right;
     * - the heading counts the raw rows, including the moved-away record.
     *
     * Documentation/Configuration/Filters.rst calls this "TYPO3 Core's normal
     * SQL-filtered behavior". The core search box behaves the same way.
     */
    #[Test]
    #[Group('filter-defect')]
    #[DataProvider('allProperties')]
    public function classicListViewEvaluatesTheFilterAgainstTheWorkspaceRow(string $property): void
    {
        $filter = $this->seedStates($property);
        $this->switchWorkspace(self::WORKSPACE);

        $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', 'list', $filter));

        $this->assertListed(self::EXPECTED_IN_WORKSPACE, $list, 'tt_content');
    }

    /**
     * The exact behaviour behind H5, per record state.
     */
    #[Test]
    #[DataProvider('allProperties')]
    public function classicListViewFiltersTheLiveRowsAndOverlaysAfterwards(string $property): void
    {
        $filter = $this->seedStates($property);
        $this->switchWorkspace(self::WORKSPACE);

        $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', 'list', $filter));

        $this->assertListed(
            ['unchanged-match', 'changed-to-miss', 'deleted-match', 'moved-in-match', 'new-match'],
            $list,
            'tt_content',
            'Listed are the records whose live row (or new/moved workspace row) matches.',
        );
        self::assertSame(6, $list->headingCount('tt_content'), 'The heading also counts the live row of the record moved away in the workspace.');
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
