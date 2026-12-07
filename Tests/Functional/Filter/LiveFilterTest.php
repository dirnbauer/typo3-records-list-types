<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Tests\Functional\Filter;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Webconsulting\RecordsListTypes\Controller\RecordListController;
use Webconsulting\RecordsListTypes\EventListener\RecordFilterQueryListener;
use Webconsulting\RecordsListTypes\Service\RecordFilterConfigurationService;
use Webconsulting\RecordsListTypes\Service\RecordFilterQueryService;

/**
 * Filters in the LIVE workspace: a filter must return exactly the live records
 * on the page that satisfy it, in every view, and the heading count must agree
 * with the rows shown.
 */
#[CoversClass(RecordFilterQueryService::class)]
#[CoversClass(RecordFilterConfigurationService::class)]
#[CoversClass(RecordFilterQueryListener::class)]
#[CoversClass(RecordListController::class)]
final class LiveFilterTest extends AbstractRecordFilterTestCase
{
    // ------------------------------------------------------------------
    // tt_content with the shipped default configuration
    // ------------------------------------------------------------------

    #[Test]
    #[DataProvider('viewModes')]
    public function textFilterMatchesEveryConfiguredFieldCaseInsensitively(string $viewMode): void
    {
        $this->seedContent();

        $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['title' => 'ALPHA']));

        // header, subheader and bodytext are the configured fields of the "title" filter.
        $this->assertListedAndCounted(['alpha', 'beta', 'gamma'], $list, 'tt_content');
    }

    #[Test]
    #[DataProvider('viewModes')]
    public function likeWildcardsInATextFilterValueDoNotActAsWildcards(string $viewMode): void
    {
        $this->seedContent();

        $percent = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['title' => 'al%a']));
        $this->assertListedAndCounted([], $percent, 'tt_content', '"al%a" must not match "Alpha report".');

        $underscore = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['title' => 'a_pha']));
        $this->assertListedAndCounted([], $underscore, 'tt_content', '"a_pha" must not match "Alpha report".');
    }

    /**
     * New finding, SQLite only. applyTextFilter() escapes "%" and "_" with a
     * backslash but builds the LIKE through ExpressionBuilder::comparison()
     * (Classes/Service/RecordFilterQueryService.php:219-229), which adds no
     * ESCAPE clause. SQLite has no default escape character, so the backslash
     * becomes part of the pattern and a value containing "%" or "_" matches
     * nothing. MySQL/MariaDB and PostgreSQL default to "\" and pass. Core's
     * ExpressionBuilder::like() adds ESCAPE '\' for exactly this reason.
     */
    #[Test]
    #[Group('filter-defect')]
    #[DataProvider('viewModes')]
    public function textFilterFindsValuesThatContainLikeWildcards(string $viewMode): void
    {
        $this->seedContent();

        $percent = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['title' => '100%']));
        $underscore = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['title' => 'sure_thing']));

        self::assertSame(
            ['100%' => ['delta'], 'sure_thing' => ['delta']],
            ['100%' => $this->listed($percent, 'tt_content'), 'sure_thing' => $this->listed($underscore, 'tt_content')],
            'The header "100% sure_thing" must be found by both values on ' . $this->databasePlatformName() . '.',
        );
    }

    #[Test]
    #[DataProvider('viewModes')]
    public function hiddenFilterSeparatesVisibleFromHiddenRecords(string $viewMode): void
    {
        $this->seedContent();

        $visible = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['hidden' => '0']));
        $this->assertListedAndCounted(['alpha', 'gamma', 'delta'], $visible, 'tt_content');

        $hidden = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['hidden' => '1']));
        $this->assertListedAndCounted(['beta'], $hidden, 'tt_content');
    }

    #[Test]
    #[DataProvider('viewModes')]
    public function dateRangeFilterOnTimestampFieldIncludesBothBoundaryDays(string $viewMode): void
    {
        $this->seedContent();

        $range = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, [
            'dateRange' => ['from' => '2026-05-10', 'to' => '2026-05-11'],
        ]));
        $this->assertListedAndCounted(['alpha', 'beta'], $range, 'tt_content');

        $fromOnly = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, [
            'dateRange' => ['from' => '2026-05-11', 'to' => ''],
        ]));
        $this->assertListedAndCounted(['beta', 'delta'], $fromOnly, 'tt_content');
    }

    #[Test]
    #[DataProvider('viewModes')]
    public function categoryFilterMatchesRecordsAssignedToTheCategory(string $viewMode): void
    {
        $this->seedContent();

        $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, [
            'categories' => (string)$this->uid('sys_category', 'cat-a'),
        ]));
        $this->assertListedAndCounted(['alpha', 'delta'], $list, 'tt_content');

        $both = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, [
            'categories' => $this->uid('sys_category', 'cat-a') . ',' . $this->uid('sys_category', 'cat-b'),
        ]));
        $this->assertListedAndCounted(['alpha', 'beta', 'delta'], $both, 'tt_content', 'A list of category uids matches any of them.');
    }

    #[Test]
    #[DataProvider('viewModes')]
    public function severalFiltersAreCombinedWithAnd(string $viewMode): void
    {
        $this->seedContent();

        $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, [
            'title' => 'alpha',
            'hidden' => '0',
            'categories' => (string)$this->uid('sys_category', 'cat-a'),
        ]));

        $this->assertListedAndCounted(['alpha'], $list, 'tt_content');
    }

    #[Test]
    #[DataProvider('viewModes')]
    public function filterAndSearchTermAreCombinedWithAnd(string $viewMode): void
    {
        $this->seedContent();

        $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['hidden' => '0'], [
            'searchTerm' => 'alpha',
        ]));

        // "beta" also contains "alpha" but is hidden.
        $this->assertListedAndCounted(['alpha', 'gamma'], $list, 'tt_content');
    }

    #[Test]
    #[DataProvider('alternativeViewModes')]
    public function filteredListKeepsTheRequestedSorting(string $viewMode): void
    {
        $this->seedContent();

        $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['hidden' => '0'], [
            'sortingMode' => ['tt_content' => 'field'],
            'sort' => ['tt_content' => ['field' => 'header', 'direction' => 'desc']],
        ]));

        self::assertSame(
            [$this->uid('tt_content', 'gamma'), $this->uid('tt_content', 'alpha'), $this->uid('tt_content', 'delta')],
            $list->uids('tt_content'),
            'Expected header descending: "Gamma", "Alpha report", "100% sure_thing".',
        );
    }

    #[Test]
    #[DataProvider('alternativeViewModes')]
    public function filterSearchTermAndSortingWorkTogether(string $viewMode): void
    {
        $this->seedContent();
        $this->add('tt_content', 'epsilon', ['header' => 'Zeta alpha', 'CType' => 'text']);

        $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['hidden' => '0'], [
            'searchTerm' => 'alpha',
            'sortingMode' => ['tt_content' => 'field'],
            'sort' => ['tt_content' => ['field' => 'header', 'direction' => 'desc']],
        ]));

        self::assertSame(
            [$this->uid('tt_content', 'epsilon'), $this->uid('tt_content', 'gamma'), $this->uid('tt_content', 'alpha')],
            $list->uids('tt_content'),
            'Visible records containing "alpha", header descending: "Zeta alpha", "Gamma", "Alpha report".',
        );
        self::assertSame(3, $list->headingCount('tt_content'));
    }

    #[Test]
    #[DataProvider('alternativeViewModes')]
    public function filterWithoutMatchShowsTheFilteredEmptyStateWithAWayOut(string $viewMode): void
    {
        $this->seedContent();

        $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['title' => 'no such content']));

        $this->assertListedAndCounted([], $list, 'tt_content');
        self::assertTrue($list->hasFilterPanel(), 'The filter panel stays visible when nothing matches.');
        self::assertSame('No records match the current filters.', $list->emptyMessage());
        $resetUrl = $list->emptyResetUrl();
        self::assertIsString($resetUrl);
        $reset = RenderedRecordList::queryOf($resetUrl);
        self::assertArrayNotHasKey('recordFilters', $reset);
        self::assertSame('tt_content', $reset['table'] ?? null);
        self::assertSame($viewMode, $reset['displayMode'] ?? null);
    }

    #[Test]
    #[DataProvider('viewModes')]
    public function filtersOnlySeeRecordsOfTheListedPage(string $viewMode): void
    {
        $this->seedContent();
        $this->add('tt_content', 'elsewhere', ['header' => 'Alpha on another page', 'CType' => 'text'], self::SECOND_STORAGE);

        $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['title' => 'alpha']));

        $this->assertListedAndCounted(['alpha', 'beta', 'gamma'], $list, 'tt_content');
    }

    #[Test]
    #[DataProvider('viewModes')]
    public function deletedRecordsNeverMatch(string $viewMode): void
    {
        $this->seedContent();
        $this->deleteRecord('tt_content', $this->uid('tt_content', 'alpha'));

        $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['title' => 'alpha']));

        $this->assertListedAndCounted(['beta', 'gamma'], $list, 'tt_content');
    }

    #[Test]
    public function filterValuesSubmittedByTheFormAsPostBodyAreApplied(): void
    {
        $this->seedContent();

        $list = $this->renderList(
            self::STORAGE,
            ['table' => 'tt_content', 'displayMode' => 'compact'],
            ['id' => (string)self::STORAGE, 'table' => 'tt_content', 'displayMode' => 'compact', 'filters' => '1', 'recordFilters' => ['tt_content' => ['hidden' => '1']]],
        );

        $this->assertListedAndCounted(['beta'], $list, 'tt_content');
    }

    // ------------------------------------------------------------------
    // Other core tables with the shipped default configuration
    // ------------------------------------------------------------------

    #[Test]
    #[DataProvider('viewModes')]
    public function pagesFiltersWorkOnSubpages(string $viewMode): void
    {
        $category = $this->add('sys_category', 'cat', ['title' => 'Page category']);
        $parent = self::SECOND_STORAGE;
        $this->add('pages', 'plain', ['title' => 'Plain page', 'doktype' => 1, 'hidden' => 0], $parent);
        $this->add('pages', 'nav', ['title' => 'Other', 'nav_title' => 'Plain navigation title', 'doktype' => 1, 'hidden' => 1], $parent);
        $this->add('pages', 'scheduled', ['title' => 'Scheduled page', 'doktype' => 1, 'hidden' => 0, 'starttime' => '2026-05-10 08:00:00', 'categories' => (string)$category], $parent);

        $title = $this->renderList($parent, self::listQuery('pages', $viewMode, ['title' => 'plain']));
        $this->assertListedAndCounted(['plain', 'nav'], $title, 'pages', 'title and nav_title are searched.');

        $hidden = $this->renderList($parent, self::listQuery('pages', $viewMode, ['hidden' => '1']));
        $this->assertListedAndCounted(['nav'], $hidden, 'pages');

        $date = $this->renderList($parent, self::listQuery('pages', $viewMode, ['dateRange' => ['from' => '2026-05-10', 'to' => '2026-05-10']]));
        $this->assertListedAndCounted(['scheduled'], $date, 'pages', 'The date alias falls back to "starttime" on pages.');

        $categories = $this->renderList($parent, self::listQuery('pages', $viewMode, ['categories' => (string)$category]));
        $this->assertListedAndCounted(['scheduled'], $categories, 'pages');
    }

    #[Test]
    #[DataProvider('viewModes')]
    public function categoryRecordsCanBeFilteredByTitleAndDate(string $viewMode): void
    {
        $this->add('sys_category', 'news', ['title' => 'News']);
        $this->add('sys_category', 'newsletter', ['title' => 'Newsletter', 'starttime' => '2026-05-10 00:00:00']);
        $this->add('sys_category', 'events', ['title' => 'Events']);

        $title = $this->renderList(self::STORAGE, self::listQuery('sys_category', $viewMode, ['title' => 'news']));
        $this->assertListedAndCounted(['news', 'newsletter'], $title, 'sys_category');

        $date = $this->renderList(self::STORAGE, self::listQuery('sys_category', $viewMode, ['dateRange' => ['from' => '2026-05-01', 'to' => '2026-05-31']]));
        $this->assertListedAndCounted(['newsletter'], $date, 'sys_category');

        self::assertSame(['title', 'dateRange'], $date->filterIds('sys_category'), 'sys_category offers no category or hidden filter.');
    }

    #[Test]
    #[DataProvider('viewModes')]
    public function frontendUsersCanBeFilteredByNameAndDisabledState(string $viewMode): void
    {
        $this->add('fe_users', 'anna', ['username' => 'anna', 'name' => 'Anna Example', 'email' => 'anna@example.org', 'password' => 'Secret-Passw0rd!']);
        $this->add('fe_users', 'bert', ['username' => 'bert', 'company' => 'Example Corp', 'password' => 'Secret-Passw0rd!', 'disable' => 1]);
        $this->add('fe_users', 'carl', ['username' => 'carl', 'email' => 'carl@other.test', 'password' => 'Secret-Passw0rd!']);

        $title = $this->renderList(self::STORAGE, self::listQuery('fe_users', $viewMode, ['title' => 'example']));
        $this->assertListedAndCounted(['anna', 'bert'], $title, 'fe_users', 'name, username, email and company are searched.');

        $disabled = $this->renderList(self::STORAGE, self::listQuery('fe_users', $viewMode, ['hidden' => '1']));
        $this->assertListedAndCounted(['bert'], $disabled, 'fe_users', 'The hidden alias resolves to fe_users.disable.');

        self::assertSame(['title', 'dateRange', 'hidden'], $disabled->filterIds('fe_users'), 'fe_users has no category field, so no category filter is offered.');
    }

    // ------------------------------------------------------------------
    // Fixture table with unusual TCA (autoDefaults apply)
    // ------------------------------------------------------------------

    #[Test]
    #[DataProvider('viewModes')]
    public function autoDefaultsAdaptToATableWithoutHiddenFieldAndWithALabelOutsideColumns(string $viewMode): void
    {
        $category = $this->add('sys_category', 'cat', ['title' => 'Item category']);
        $one = $this->add(self::ITEM_TABLE, 'one', ['name' => 'First', 'categories' => (string)$category]);
        $two = $this->add(self::ITEM_TABLE, 'two', ['name' => 'Second']);
        // "internal_code" is the label field but no TCA column, so DataHandler cannot write it.
        $this->connection(self::ITEM_TABLE)->update(self::ITEM_TABLE, ['internal_code' => 'CODE-ONE'], ['uid' => $one]);
        $this->connection(self::ITEM_TABLE)->update(self::ITEM_TABLE, ['internal_code' => 'CODE-TWO', 'crdate' => (int)strtotime('2020-01-15 12:00:00')], ['uid' => $two]);

        $panel = $this->renderList(self::STORAGE, self::listQuery(self::ITEM_TABLE, $viewMode));
        self::assertSame(
            ['title', 'dateRange', 'categories'],
            $panel->filterIds(self::ITEM_TABLE),
            'Without enablecolumns.disabled the hidden filter is skipped; the others are offered.',
        );

        $title = $this->renderList(self::STORAGE, self::listQuery(self::ITEM_TABLE, $viewMode, ['title' => 'code-two']));
        $this->assertListedAndCounted(['two'], $title, self::ITEM_TABLE, 'The title alias searches the ctrl.label column.');

        $date = $this->renderList(self::STORAGE, self::listQuery(self::ITEM_TABLE, $viewMode, ['dateRange' => ['from' => '2020-01-15', 'to' => '2020-01-15']]));
        $this->assertListedAndCounted(['two'], $date, self::ITEM_TABLE, 'The date alias falls back to ctrl.crdate.');

        $categories = $this->renderList(self::STORAGE, self::listQuery(self::ITEM_TABLE, $viewMode, ['categories' => (string)$category]));
        $this->assertListedAndCounted(['one'], $categories, self::ITEM_TABLE);
    }

    // ------------------------------------------------------------------
    // H4: date ranges on integer, native DATE and native DATETIME columns
    // ------------------------------------------------------------------

    #[Test]
    #[DataProvider('viewModes')]
    public function dateRangeOnIntegerTimestampCoversTheWholeEndDay(string $viewMode): void
    {
        $this->seedDatedItems('stamp');
        $this->configureItemFilters('when', "when.type = dateRange\nwhen.field = stamp");

        $list = $this->renderList(self::STORAGE, self::listQuery(self::ITEM_TABLE, $viewMode, ['when' => ['from' => '2026-05-10', 'to' => '2026-05-10']]));

        $this->assertListedAndCounted(['midnight', 'afternoon', 'last-second'], $list, self::ITEM_TABLE);
    }

    #[Test]
    #[DataProvider('viewModes')]
    public function dateRangeOnNativeDateColumnCoversTheEndDay(string $viewMode): void
    {
        $this->add(self::ITEM_TABLE, 'day-before', ['name' => 'a', 'native_date' => '2026-05-09']);
        $this->add(self::ITEM_TABLE, 'the-day', ['name' => 'b', 'native_date' => '2026-05-10']);
        $this->add(self::ITEM_TABLE, 'day-after', ['name' => 'c', 'native_date' => '2026-05-11']);
        $this->add(self::ITEM_TABLE, 'no-date', ['name' => 'd']);
        $this->configureItemFilters('when', "when.type = dateRange\nwhen.field = native_date");

        $day = $this->renderList(self::STORAGE, self::listQuery(self::ITEM_TABLE, $viewMode, ['when' => ['from' => '2026-05-10', 'to' => '2026-05-10']]));
        $this->assertListedAndCounted(['the-day'], $day, self::ITEM_TABLE);

        $until = $this->renderList(self::STORAGE, self::listQuery(self::ITEM_TABLE, $viewMode, ['when' => ['from' => '', 'to' => '2026-05-10']]));
        $this->assertListedAndCounted(['day-before', 'the-day'], $until, self::ITEM_TABLE, 'A NULL date matches no range.');
    }

    /**
     * H4, confirmed. RecordFilterQueryService::normalizeDateValue() returns the
     * bare ISO date for native date/time columns
     * (Classes/Service/RecordFilterQueryService.php:570-572), so the "to" bound
     * of a DATETIME column is compared as "2026-05-10 00:00:00" and every
     * record later on the end day is dropped. The $endOfDay argument is only
     * honoured for integer timestamps (line 573).
     */
    #[Test]
    #[Group('filter-defect')]
    #[DataProvider('viewModes')]
    public function dateRangeOnNativeDatetimeColumnCoversTheWholeEndDay(string $viewMode): void
    {
        $this->seedDatedItems('native_datetime');
        $this->configureItemFilters('when', "when.type = dateRange\nwhen.field = native_datetime");

        $list = $this->renderList(self::STORAGE, self::listQuery(self::ITEM_TABLE, $viewMode, ['when' => ['from' => '2026-05-10', 'to' => '2026-05-10']]));

        $this->assertListed(
            ['midnight', 'afternoon', 'last-second'],
            $list,
            self::ITEM_TABLE,
            'All three records are dated 2026-05-10. On ' . $this->databasePlatformName() . ' the "to" bound keeps at most the one at 00:00:00.',
        );
    }

    #[Test]
    #[DataProvider('viewModes')]
    public function dateRangeFromBoundOnNativeDatetimeColumnStartsAtMidnight(string $viewMode): void
    {
        $this->seedDatedItems('native_datetime');
        $this->configureItemFilters('when', "when.type = dateRange\nwhen.field = native_datetime");

        $list = $this->renderList(self::STORAGE, self::listQuery(self::ITEM_TABLE, $viewMode, ['when' => ['from' => '2026-05-10', 'to' => '']]));

        $this->assertListedAndCounted(['midnight', 'afternoon', 'last-second', 'next-midnight'], $list, self::ITEM_TABLE);
    }

    #[Test]
    #[DataProvider('viewModes')]
    public function dateRangeNeverMatchesNullInANullableTimestampColumn(string $viewMode): void
    {
        $this->add(self::ITEM_TABLE, 'dated', ['name' => 'a', 'nullable_stamp' => '2026-05-10 09:00:00']);
        $this->add(self::ITEM_TABLE, 'null', ['name' => 'b']);
        $this->configureItemFilters('when', "when.type = dateRange\nwhen.field = nullable_stamp");

        $until = $this->renderList(self::STORAGE, self::listQuery(self::ITEM_TABLE, $viewMode, ['when' => ['from' => '', 'to' => '2026-12-31']]));
        $this->assertListedAndCounted(['dated'], $until, self::ITEM_TABLE);

        $from = $this->renderList(self::STORAGE, self::listQuery(self::ITEM_TABLE, $viewMode, ['when' => ['from' => '2026-01-01', 'to' => '']]));
        $this->assertListedAndCounted(['dated'], $from, self::ITEM_TABLE);
    }

    /**
     * New finding. An integer timestamp column stores "no date" as 0. With only
     * the "to" bound set, applyDateRangeFilter() adds "field <= <end of day>"
     * (Classes/Service/RecordFilterQueryService.php:284-291), which every
     * undated record satisfies. The "from" bound excludes the same records, so
     * the two halves of the range disagree about records without a date. The
     * shipped defaults hit this: tt_content.date and pages.starttime are 0 for
     * most records.
     */
    #[Test]
    #[Group('filter-defect')]
    #[DataProvider('viewModes')]
    public function dateRangeWithOnlyAnEndDateDoesNotMatchRecordsWithoutDate(string $viewMode): void
    {
        $this->seedContent();

        $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['dateRange' => ['from' => '', 'to' => '2026-05-10']]));

        $this->assertListed(
            ['alpha'],
            $list,
            'tt_content',
            '"gamma" has no date (tt_content.date = 0) and must not match "until 2026-05-10".',
        );
    }

    // ------------------------------------------------------------------
    // Select and boolean filters (H9 on the default database)
    // ------------------------------------------------------------------

    #[Test]
    #[DataProvider('viewModes')]
    public function selectFilterOffersTheStaticTcaItemsAndMatchesExactly(string $viewMode): void
    {
        $this->add(self::ITEM_TABLE, 'draft', ['name' => 'a', 'status' => 'draft']);
        $this->add(self::ITEM_TABLE, 'published', ['name' => 'b', 'status' => 'published']);
        $this->add(self::ITEM_TABLE, 'archived', ['name' => 'c', 'status' => 'archived']);
        $this->configureItemFilters('status', "status.type = select\nstatus.field = status");

        $list = $this->renderList(self::STORAGE, self::listQuery(self::ITEM_TABLE, $viewMode, ['status' => 'published']));

        $this->assertListedAndCounted(['published'], $list, self::ITEM_TABLE);
        self::assertSame(
            ['' => 'Any', 'draft' => 'Draft', 'published' => 'Published', 'archived' => 'Archived'],
            $list->filterOptions(self::ITEM_TABLE, 'status'),
        );
    }

    #[Test]
    #[DataProvider('viewModes')]
    public function selectFilterOnTheStringColumnHeaderLayoutMatchesNumericLookingValues(string $viewMode): void
    {
        $this->seedContent();
        $this->setPageTsConfig(self::STORAGE, "mod.web_list.filters.table.tt_content {\n fields = layout\n layout.type = select\n layout.field = header_layout\n}");

        $hundred = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['layout' => '100']));
        $this->assertListedAndCounted(['beta'], $hundred, 'tt_content');

        $default = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['layout' => '0']));
        $this->assertListedAndCounted(['gamma', 'delta'], $default, 'tt_content');
    }

    /**
     * New finding, related to H9. applyExactFilter() turns every numeric-looking
     * filter value into an integer before binding it
     * (Classes/Service/RecordFilterQueryService.php:248-249). For a string
     * column the option values "1" and "01" are different, but both are sent
     * as integer 1, so selecting "01" also returns the records stored as "1".
     */
    #[Test]
    #[Group('filter-defect')]
    #[DataProvider('viewModes')]
    public function selectFilterDistinguishesStringValuesThatAreNumericallyEqual(string $viewMode): void
    {
        $this->add(self::ITEM_TABLE, 'one', ['name' => 'a', 'code' => '1']);
        $this->add(self::ITEM_TABLE, 'leading-zero', ['name' => 'b', 'code' => '01']);
        $this->add(self::ITEM_TABLE, 'hundred', ['name' => 'c', 'code' => '100']);
        $this->configureItemFilters('code', "code.type = select\ncode.field = code");
        self::assertSame(
            ['01', '1', '100'],
            $this->storedValues(self::ITEM_TABLE, 'code'),
            'Fixture check: the three codes are stored as distinct strings.',
        );

        $list = $this->renderList(self::STORAGE, self::listQuery(self::ITEM_TABLE, $viewMode, ['code' => '01']));

        $this->assertListed(['leading-zero'], $list, self::ITEM_TABLE, 'Selecting the option "01" must not return the record stored as "1".');
    }

    #[Test]
    #[DataProvider('viewModes')]
    public function booleanFilterWorksOnAnyCheckboxField(string $viewMode): void
    {
        $this->add(self::ITEM_TABLE, 'flagged', ['name' => 'a', 'flag' => 1]);
        $this->add(self::ITEM_TABLE, 'plain', ['name' => 'b', 'flag' => 0]);
        $this->configureItemFilters('flag', "flag.type = boolean\nflag.field = flag\nflag.trueLabel = Flagged\nflag.falseLabel = Not flagged");

        $list = $this->renderList(self::STORAGE, self::listQuery(self::ITEM_TABLE, $viewMode, ['flag' => '1']));

        $this->assertListedAndCounted(['flagged'], $list, self::ITEM_TABLE);
        self::assertSame(['' => 'Any', '0' => 'Not flagged', '1' => 'Flagged'], $list->filterOptions(self::ITEM_TABLE, 'flag'));
    }

    /**
     * Documents a limitation: getSelectOptions() only reads static TCA "items"
     * (Classes/Service/RecordFilterConfigurationService.php:652-674). A select
     * field whose options come from itemsProcFunc or foreign_table yields no
     * options, buildSelectFilter() returns null and the configured filter is
     * dropped without any hint to the integrator or editor.
     */
    #[Test]
    public function selectFilterOnFieldWithoutStaticItemsIsSilentlyNotOffered(): void
    {
        $this->add(self::ITEM_TABLE, 'low', ['name' => 'a', 'proc_level' => 'low', 'related_page' => self::ROOT_PAGE]);
        $this->configureItemFilters('level,related,name', implode("\n", [
            'level.type = select',
            'level.field = proc_level',
            'related.type = select',
            'related.field = related_page',
            'name.type = text',
            'name.field = name',
        ]));

        $list = $this->renderList(self::STORAGE, self::listQuery(self::ITEM_TABLE, 'compact', ['level' => 'high', 'related' => '999']));

        self::assertSame(['name'], $list->filterIds(self::ITEM_TABLE), 'Only the text filter is offered.');
        $this->assertListedAndCounted(['low'], $list, self::ITEM_TABLE, 'Values for the dropped filters are ignored.');
    }

    // ------------------------------------------------------------------
    // H10: case-insensitivity beyond ASCII
    // ------------------------------------------------------------------

    /**
     * H10, confirmed on SQLite. The LIVE path compares
     * LOWER(CAST(field AS text)) LIKE LOWER(:value)
     * (Classes/Service/RecordFilterQueryService.php:225-229). SQLite's LOWER()
     * and LIKE fold ASCII only, so "ä" does not find "Ärger". MySQL/MariaDB and
     * PostgreSQL with a UTF-8 locale fold it; there this test passes.
     */
    #[Test]
    #[Group('filter-defect')]
    public function textFilterIsCaseInsensitiveForNonAsciiLetters(): void
    {
        $this->add('tt_content', 'umlaut', ['header' => 'Ärger im Büro', 'CType' => 'text']);
        $this->add('tt_content', 'accent', ['header' => 'École', 'CType' => 'text']);
        $this->add('tt_content', 'other', ['header' => 'Nothing special', 'CType' => 'text']);

        $umlaut = $this->renderList(self::STORAGE, self::listQuery('tt_content', 'compact', ['title' => 'ärger']));
        $accent = $this->renderList(self::STORAGE, self::listQuery('tt_content', 'compact', ['title' => 'école']));

        self::assertSame(
            ['ärger' => ['umlaut'], 'école' => ['accent']],
            ['ärger' => $this->listed($umlaut, 'tt_content'), 'école' => $this->listed($accent, 'tt_content')],
            'Lower-case input must find the capitalised non-ASCII headers in LIVE on ' . $this->databasePlatformName() . '.',
        );
    }

    // ------------------------------------------------------------------
    // Configuration switches
    // ------------------------------------------------------------------

    /**
     * @param list<string> $expectedFilterIds
     */
    #[Test]
    #[DataProvider('disablingConfigurations')]
    public function disabledFiltersAreNeitherOfferedNorApplied(string $tsConfig, array $expectedFilterIds): void
    {
        $this->seedContent();
        $this->setPageTsConfig(self::STORAGE, $tsConfig);

        foreach (['list', 'compact'] as $viewMode) {
            $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['hidden' => '1']));

            self::assertSame($expectedFilterIds, $list->filterIds('tt_content'), $viewMode);
            $this->assertListedAndCounted(
                ['alpha', 'beta', 'gamma', 'delta'],
                $list,
                'tt_content',
                'A value for a filter that is not offered must not narrow the ' . $viewMode . ' view.',
            );
        }
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function disablingConfigurations(): iterable
    {
        yield 'feature disabled' => ['mod.web_list.filters.enabled = 0', []];
        yield 'table disabled' => ['mod.web_list.filters.table.tt_content.enabled = 0', []];
        yield 'fields = none' => ['mod.web_list.filters.table.tt_content.fields = none', []];
        yield 'single filter disabled' => ['mod.web_list.filters.table.tt_content.hidden.enabled = 0', ['title', 'dateRange', 'categories']];
        yield 'preset disabled' => ['mod.web_list.filters.presets.hidden.enabled = 0', ['title', 'dateRange', 'categories']];
        yield 'filter removed from fields' => ['mod.web_list.filters.table.tt_content.fields = title', ['title']];
    }

    /**
     * New finding. The alternative views decide to render the panel from the
     * visibility flag and the selected table only
     * (Classes/Service/RecordFilterViewDataFactory.php:35), not from whether
     * the table has any filter. The "show filters" flag is stored once per
     * user for the whole module, so a table without filters shows an empty
     * "Filters" box. The classic List View checks for items first
     * (Classes/EventListener/RecordFilterAdditionalContentListener.php:45).
     */
    #[Test]
    #[Group('filter-defect')]
    #[DataProvider('alternativeViewModes')]
    public function noEmptyFilterPanelIsRenderedForATableWithoutFilters(string $viewMode): void
    {
        $this->seedContent();
        $this->setPageTsConfig(self::STORAGE, 'mod.web_list.filters.table.tt_content.fields = none');

        $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode));

        self::assertSame([], $list->filterIds('tt_content'));
        self::assertFalse(
            $list->hasFilterPanel(),
            'No filter is configured, but a panel is rendered: ' . var_export($list->text('section.recordlist-filters-block'), true),
        );
    }

    #[Test]
    #[DataProvider('viewModes')]
    public function unknownFilterTypeIsIgnored(string $viewMode): void
    {
        $this->seedContent();
        $this->setPageTsConfig(self::STORAGE, "mod.web_list.filters.table.tt_content {\n fields = title,fancy\n fancy.type = slider\n fancy.field = hidden\n}");

        $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['fancy' => '1']));

        self::assertSame(['title'], $list->filterIds('tt_content'));
        $this->assertListedAndCounted(['alpha', 'beta', 'gamma', 'delta'], $list, 'tt_content');
    }

    // ------------------------------------------------------------------
    // H14: field validation and injection
    // ------------------------------------------------------------------

    #[Test]
    #[DataProvider('viewModes')]
    public function filterOnAFieldThatDoesNotExistIsSkipped(string $viewMode): void
    {
        $this->seedContent();
        $this->setPageTsConfig(self::STORAGE, implode("\n", [
            'mod.web_list.filters.table.tt_content {',
            ' fields = ghostText,ghostFlag,ghostDate,ghostSelect,title',
            ' ghostText.type = text',
            ' ghostText.fields = no_such_column, also_missing',
            ' ghostFlag.type = boolean',
            ' ghostFlag.field = no_such_column',
            ' ghostDate.type = dateRange',
            ' ghostDate.field = no_such_column',
            ' ghostSelect.type = select',
            ' ghostSelect.field = no_such_column',
            '}',
        ]));

        $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, [
            'ghostText' => 'x',
            'ghostFlag' => '1',
            'ghostDate' => ['from' => '2026-01-01', 'to' => '2026-12-31'],
            'ghostSelect' => '1',
        ]));

        self::assertSame(['title'], $list->filterIds('tt_content'));
        $this->assertListedAndCounted(['alpha', 'beta', 'gamma', 'delta'], $list, 'tt_content');
    }

    #[Test]
    #[DataProvider('viewModes')]
    public function filtersOnUidAndPidAreAcceptedAndWork(string $viewMode): void
    {
        $this->seedContent();
        $this->setPageTsConfig(self::STORAGE, "mod.web_list.filters.table.tt_content {\n fields = id,parent\n id.type = text\n id.field = uid\n parent.type = boolean\n parent.field = pid\n}");

        $byUid = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['id' => (string)$this->uid('tt_content', 'beta')]));
        $this->assertListed(['beta'], $byUid, 'tt_content', 'A text filter on uid is a substring match on the number.');

        $byPid = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['parent' => (string)self::STORAGE]));
        $this->assertListedAndCounted(['alpha', 'beta', 'gamma', 'delta'], $byPid, 'tt_content');
    }

    /**
     * H14, new finding. fieldExists() accepts every TCA column
     * (Classes/Service/RecordFilterConfigurationService.php:103-107), also one
     * that has no database column such as type "none". The filter is offered,
     * and applying it produces SQL that references a column that is not there.
     *
     * - SQLite reads the unknown quoted identifier as a string literal, so the
     *   condition is false for every row: the list is silently empty.
     * - MySQL/MariaDB and PostgreSQL raise an error. In the alternative views
     *   getRecordsUsingDbList() and getRecordCountUsingDbList() swallow it
     *   (Classes/Controller/RecordListController.php:986 and 1045) and the
     *   editor sees "No records match the current filters"; in the classic
     *   List View the exception escapes.
     */
    #[Test]
    #[Group('filter-defect')]
    #[DataProvider('viewModes')]
    public function filterOnATcaColumnWithoutDatabaseColumnIsNotOffered(string $viewMode): void
    {
        $this->add(self::ITEM_TABLE, 'one', ['name' => 'First']);
        $this->configureItemFilters('note', "note.type = text\nnote.field = virtual_note");

        $list = $this->renderList(self::STORAGE, self::listQuery(self::ITEM_TABLE, $viewMode, ['note' => 'anything']));

        self::assertSame(
            ['offered filters' => [], 'listed records' => ['one']],
            ['offered filters' => $list->filterIds(self::ITEM_TABLE), 'listed records' => $this->listed($list, self::ITEM_TABLE)],
            'A filter on the column-less TCA field "virtual_note" must not be offered and must not empty the list.',
        );
    }

    /**
     * @param array<string, mixed> $filterValues
     * @param list<string> $expected
     */
    #[Test]
    #[DataProvider('hostileFilterValues')]
    public function hostileFilterValuesAreBoundAsParameters(array $filterValues, array $expected): void
    {
        $this->seedContent();

        foreach (['list', 'compact'] as $viewMode) {
            $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, $filterValues));

            $this->assertListedAndCounted($expected, $list, 'tt_content', $viewMode . ' view');
        }
        self::assertCount(4, $this->rawRows('tt_content', 'deleted = 0'), 'No statement smuggled in through a filter value was executed.');
    }

    /**
     * @return iterable<string, array{array<string, mixed>, list<string>}>
     */
    public static function hostileFilterValues(): iterable
    {
        yield 'text: quote breaking out of the literal' => [['title' => "' OR '1'='1"], []];
        yield 'text: stacked statement' => [['title' => "x'; DELETE FROM tt_content; --"], []];
        yield 'category: sub-select in the IN list' => [['categories' => '0) OR (1=1'], ['alpha', 'beta', 'gamma', 'delta']];
        yield 'category: only non-numeric parts' => [['categories' => 'abc,-5,0'], ['alpha', 'beta', 'gamma', 'delta']];
        yield 'date: quote in the from bound' => [['dateRange' => ['from' => "2026-05-10' OR '1'='1", 'to' => '']], ['alpha', 'beta', 'gamma', 'delta']];
        yield 'nested array where a scalar is expected' => [['title' => ['a' => ['b' => 'c']], 'hidden' => ['x' => '1']], ['alpha', 'beta', 'gamma', 'delta']];
    }

    /**
     * H9, refuted as stated and confirmed in the opposite direction; not
     * reproducible on SQLite. Binding the integer 100 against the string
     * column header_layout works on every tested database, see
     * selectFilterOnTheStringColumnHeaderLayoutMatchesNumericLookingValues().
     * The mismatch that does bite is a non-numeric value for an integer
     * column: applyExactFilter() binds it as a string
     * (Classes/Service/RecordFilterQueryService.php:248-249).
     *
     * - MySQL/MariaDB cast "1 OR 1=1" to 1 and list the hidden records.
     * - PostgreSQL rejects it ("invalid input syntax for type smallint"). The
     *   classic List View then fails with an exception, the alternative views
     *   swallow it and show an empty list.
     * - SQLite compares integer with text and matches nothing.
     *
     * The value only arrives through a hand-written URL; the panel offers
     * "0" and "1".
     */
    #[Test]
    #[Group('filter-defect')]
    #[DataProvider('listAndCompactViewModes')]
    public function booleanFilterWithANonNumericValueMatchesNothing(string $viewMode): void
    {
        if ($this->databasePlatformName() === 'SQLite') {
            self::markTestSkipped('SQLite neither casts nor rejects the value; the defect needs MySQL/MariaDB or PostgreSQL.');
        }
        $this->seedContent();

        $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['hidden' => '1 OR 1=1']));

        $this->assertListed([], $list, 'tt_content', 'Result on ' . $this->databasePlatformName() . '.');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function listAndCompactViewModes(): iterable
    {
        yield 'list' => ['list'];
        yield 'compact' => ['compact'];
    }

    #[Test]
    #[DataProvider('viewModes')]
    public function submittedValuesAndCategoryTitlesAreEscapedInThePanel(string $viewMode): void
    {
        $this->seedContent();
        $this->add('sys_category', 'markup', ['title' => 'Bold <b>category</b> "quoted"']);
        $payload = '"><script>alert(1)</script>';

        $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, [
            'title' => $payload,
            'dateRange' => ['from' => $payload, 'to' => $payload],
        ]));

        self::assertStringNotContainsString('<script>alert(1)</script>', $list->html);
        self::assertStringNotContainsString('<b>category</b>', $list->html);
        self::assertSame(
            [$payload],
            $list->attributeValues('input[name="recordFilters[tt_content][title]"]', 'value'),
            'The submitted value is shown again in the text field, as text.',
        );
        self::assertContains('Bold <b>category</b> "quoted"', $list->filterOptions('tt_content', 'categories'));
    }

    #[Test]
    public function categoryFilterWithMixedValidAndInvalidUidsUsesTheValidOnes(): void
    {
        $this->seedContent();

        $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', 'compact', [
            'categories' => $this->uid('sys_category', 'cat-b') . ",0,abc,-1,' OR 1=1",
        ]));

        $this->assertListedAndCounted(['beta'], $list, 'tt_content');
    }

    // ------------------------------------------------------------------
    // Fixtures
    // ------------------------------------------------------------------

    /**
     * Four content elements that differ in every filterable property.
     */
    private function seedContent(): void
    {
        $catA = $this->add('sys_category', 'cat-a', ['title' => 'Category A']);
        $catB = $this->add('sys_category', 'cat-b', ['title' => 'Category B']);
        $this->add('tt_content', 'alpha', [
            'header' => 'Alpha report', 'CType' => 'text', 'date' => '2026-05-10 00:00:00',
            'header_layout' => '2', 'categories' => (string)$catA,
        ]);
        $this->add('tt_content', 'beta', [
            'header' => 'Beta notes', 'subheader' => 'ALPHA inside the subheader', 'CType' => 'text', 'hidden' => 1,
            'date' => '2026-05-11 00:00:00', 'header_layout' => '100', 'categories' => (string)$catB,
        ]);
        $this->add('tt_content', 'gamma', [
            'header' => 'Gamma', 'bodytext' => 'The body mentions alpha.', 'CType' => 'text',
        ]);
        $this->add('tt_content', 'delta', [
            'header' => '100% sure_thing', 'CType' => 'text', 'date' => '2026-06-01 00:00:00', 'categories' => (string)$catA,
        ]);
        self::assertSame(
            [(int)strtotime('2026-05-10 00:00:00'), (int)strtotime('2026-05-11 00:00:00'), 0, (int)strtotime('2026-06-01 00:00:00')],
            array_map(intval(...), $this->storedValues('tt_content', 'date', 'uid')),
            'Fixture check: tt_content.date holds the expected timestamps.',
        );
    }

    /**
     * Records around the end of 2026-05-10 in the given datetime field.
     */
    private function seedDatedItems(string $field): void
    {
        $this->add(self::ITEM_TABLE, 'day-before', ['name' => 'a', $field => '2026-05-09 23:59:59']);
        $this->add(self::ITEM_TABLE, 'midnight', ['name' => 'b', $field => '2026-05-10 00:00:00']);
        $this->add(self::ITEM_TABLE, 'afternoon', ['name' => 'c', $field => '2026-05-10 14:30:00']);
        $this->add(self::ITEM_TABLE, 'last-second', ['name' => 'd', $field => '2026-05-10 23:59:59']);
        $this->add(self::ITEM_TABLE, 'next-midnight', ['name' => 'e', $field => '2026-05-11 00:00:00']);

        $stored = $this->storedValues(self::ITEM_TABLE, $field, 'uid');
        $expected = ['2026-05-09 23:59:59', '2026-05-10 00:00:00', '2026-05-10 14:30:00', '2026-05-10 23:59:59', '2026-05-11 00:00:00'];
        if ($field === 'stamp') {
            $expected = array_map(static fn(string $date): int => (int)strtotime($date), $expected);
            $stored = array_map(intval(...), $stored);
        }
        self::assertSame($expected, $stored, 'Fixture check: ' . $field . ' holds the expected values.');
    }

    /**
     * Replaces the filters of the fixture item table.
     */
    private function configureItemFilters(string $filterIds, string $definitions): void
    {
        $this->setPageTsConfig(
            self::STORAGE,
            'mod.web_list.filters.table.' . self::ITEM_TABLE . " {\n fields = " . $filterIds . "\n" . $definitions . "\n}",
        );
    }
}
