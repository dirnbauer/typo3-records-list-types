<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Tests\Functional\Filter;

use PHPUnit\Framework\Attributes\CoversClass;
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
    #[Test]
    public function allViewsApplyDefaultFiltersIdentically(): void
    {
        $this->seedContent();
        $catA = (string)$this->uid('sys_category', 'cat-a');

        foreach (['list', 'grid', 'compact', 'teaser'] as $viewMode) {
            // header, subheader and bodytext are the configured fields of the "title" filter.
            $text = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['title' => 'ALPHA']));
            $this->assertListedAndCounted(['alpha', 'beta', 'gamma'], $text, 'tt_content', $viewMode . ' text');

            $visible = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['hidden' => '0']));
            $this->assertListedAndCounted(['alpha', 'gamma', 'delta'], $visible, 'tt_content', $viewMode . ' visible');

            $hidden = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['hidden' => '1']));
            $this->assertListedAndCounted(['beta'], $hidden, 'tt_content', $viewMode . ' hidden');

            $range = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, [
                'dateRange' => ['from' => '2026-05-10', 'to' => '2026-05-11'],
            ]));
            $this->assertListedAndCounted(['alpha', 'beta'], $range, 'tt_content', $viewMode . ' dateRange');

            $category = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['categories' => $catA]));
            $this->assertListedAndCounted(['alpha', 'delta'], $category, 'tt_content', $viewMode . ' category');

            $combined = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, [
                'title' => 'alpha',
                'hidden' => '0',
                'categories' => $catA,
            ]));
            $this->assertListedAndCounted(['alpha'], $combined, 'tt_content', $viewMode . ' combined AND');

            // "beta" also contains "alpha" but is hidden.
            $withSearch = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['hidden' => '0'], [
                'searchTerm' => 'alpha',
            ]));
            $this->assertListedAndCounted(['alpha', 'gamma'], $withSearch, 'tt_content', $viewMode . ' filter + search');
        }
    }

    #[Test]
    public function ttContentWildcardsRangesCategoriesSortingEmptyStatePostPageIsolationAndDeletion(): void
    {
        $this->seedContent();
        $catA = $this->uid('sys_category', 'cat-a');
        $catB = $this->uid('sys_category', 'cat-b');

        foreach (['list', 'compact'] as $viewMode) {
            // LIKE wildcards in input must not act as wildcards.
            $percentMiss = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['title' => 'al%a']));
            $this->assertListedAndCounted([], $percentMiss, 'tt_content', '"al%a" must not match "Alpha report".');
            $underscoreMiss = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['title' => 'a_pha']));
            $this->assertListedAndCounted([], $underscoreMiss, 'tt_content', '"a_pha" must not match "Alpha report".');

            // Values containing literal LIKE wildcards must be found.
            $percentHit = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['title' => '100%']));
            $underscoreHit = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['title' => 'sure_thing']));
            self::assertSame(
                ['100%' => ['delta'], 'sure_thing' => ['delta']],
                ['100%' => $this->listed($percentHit, 'tt_content'), 'sure_thing' => $this->listed($underscoreHit, 'tt_content')],
                'The header "100% sure_thing" must be found by both values on ' . $this->databasePlatformName() . '.',
            );

            // Open-ended date ranges: from-only includes end, to-only excludes zero-date "gamma".
            $fromOnly = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, [
                'dateRange' => ['from' => '2026-05-11', 'to' => ''],
            ]));
            $this->assertListedAndCounted(['beta', 'delta'], $fromOnly, 'tt_content', $viewMode);

            $toOnly = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, [
                'dateRange' => ['from' => '', 'to' => '2026-05-10'],
            ]));
            $this->assertListed(['alpha'], $toOnly, 'tt_content', '"gamma" has date = 0 and must not match.');

            // Multiple categories (OR) and mixed valid/invalid category UIDs.
            $bothCats = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, [
                'categories' => $catA . ',' . $catB,
            ]));
            $this->assertListedAndCounted(['alpha', 'beta', 'delta'], $bothCats, 'tt_content', $viewMode);
        }

        $mixedCats = $this->renderList(self::STORAGE, self::listQuery('tt_content', 'compact', [
            'categories' => $catB . ",0,abc,-1,' OR 1=1",
        ]));
        $this->assertListedAndCounted(['beta'], $mixedCats, 'tt_content');

        // Form POST body submission.
        $posted = $this->renderList(
            self::STORAGE,
            ['table' => 'tt_content', 'displayMode' => 'compact'],
            ['id' => (string)self::STORAGE, 'table' => 'tt_content', 'displayMode' => 'compact', 'filters' => '1', 'recordFilters' => ['tt_content' => ['hidden' => '1']]],
        );
        $this->assertListedAndCounted(['beta'], $posted, 'tt_content');

        // Sorting with filters, and empty state with reset URL across alternative views.
        foreach (['grid', 'compact', 'teaser'] as $viewMode) {
            $sorted = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['hidden' => '0'], [
                'sortingMode' => ['tt_content' => 'field'],
                'sort' => ['tt_content' => ['field' => 'header', 'direction' => 'desc']],
            ]));
            self::assertSame(
                [$this->uid('tt_content', 'gamma'), $this->uid('tt_content', 'alpha'), $this->uid('tt_content', 'delta')],
                $sorted->uids('tt_content'),
                $viewMode . ' sorting descending',
            );

            $empty = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['title' => 'no such content']));
            $this->assertListedAndCounted([], $empty, 'tt_content', $viewMode);
            self::assertTrue($empty->hasFilterPanel(), 'The filter panel stays visible when nothing matches.');
            self::assertSame('No records match the current filters.', $empty->emptyMessage());
            $resetUrl = $empty->emptyResetUrl();
            self::assertIsString($resetUrl);
            $reset = RenderedRecordList::queryOf($resetUrl);
            self::assertArrayNotHasKey('recordFilters', $reset);
            self::assertSame('tt_content', $reset['table'] ?? null);
            self::assertSame($viewMode, $reset['displayMode'] ?? null);
        }

        // Filter + search + sorting combined.
        $this->add('tt_content', 'epsilon', ['header' => 'Zeta alpha', 'CType' => 'text']);
        foreach (['grid', 'compact'] as $viewMode) {
            $sortedSearch = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['hidden' => '0'], [
                'searchTerm' => 'alpha',
                'sortingMode' => ['tt_content' => 'field'],
                'sort' => ['tt_content' => ['field' => 'header', 'direction' => 'desc']],
            ]));
            self::assertSame(
                [$this->uid('tt_content', 'epsilon'), $this->uid('tt_content', 'gamma'), $this->uid('tt_content', 'alpha')],
                $sortedSearch->uids('tt_content'),
                $viewMode . ' filter + search + sorting',
            );
            self::assertSame(3, $sortedSearch->headingCount('tt_content'));
        }

        // Page isolation & deleted record exclusion.
        $this->add('tt_content', 'elsewhere', ['header' => 'Alpha on another page', 'CType' => 'text'], self::SECOND_STORAGE);
        $this->deleteRecord('tt_content', $this->uid('tt_content', 'alpha'));
        foreach (['list', 'compact'] as $viewMode) {
            $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['title' => 'alpha']));
            $this->assertListedAndCounted(['beta', 'gamma', 'epsilon'], $list, 'tt_content', $viewMode);
        }
    }

    #[Test]
    public function coreTablesAndAutoDefaultsAdaptFiltersToTableSchema(): void
    {
        // pages subpages
        $pageCategory = $this->add('sys_category', 'page-cat', ['title' => 'Page category']);
        $parent = self::SECOND_STORAGE;
        $this->add('pages', 'plain', ['title' => 'Plain page', 'doktype' => 1, 'hidden' => 0], $parent);
        $this->add('pages', 'nav', ['title' => 'Other', 'nav_title' => 'Plain navigation title', 'doktype' => 1, 'hidden' => 1], $parent);
        $this->add('pages', 'scheduled', ['title' => 'Scheduled page', 'doktype' => 1, 'hidden' => 0, 'starttime' => '2026-05-10 08:00:00', 'categories' => (string)$pageCategory], $parent);

        // sys_category
        $this->add('sys_category', 'news', ['title' => 'News']);
        $this->add('sys_category', 'newsletter', ['title' => 'Newsletter', 'starttime' => '2026-05-10 00:00:00']);
        $this->add('sys_category', 'events', ['title' => 'Events']);

        // fe_users
        $this->add('fe_users', 'anna', ['username' => 'anna', 'name' => 'Anna Example', 'email' => 'anna@example.org', 'password' => 'Secret-Passw0rd!']);
        $this->add('fe_users', 'bert', ['username' => 'bert', 'company' => 'Example Corp', 'password' => 'Secret-Passw0rd!', 'disable' => 1]);
        $this->add('fe_users', 'carl', ['username' => 'carl', 'email' => 'carl@other.test', 'password' => 'Secret-Passw0rd!']);

        // ITEM_TABLE: no enablecolumns.disabled, ctrl.label ("internal_code") outside TCA columns
        $one = $this->add(self::ITEM_TABLE, 'one', ['name' => 'First', 'categories' => (string)$pageCategory]);
        $two = $this->add(self::ITEM_TABLE, 'two', ['name' => 'Second']);
        $this->connection(self::ITEM_TABLE)->update(self::ITEM_TABLE, ['internal_code' => 'CODE-ONE'], ['uid' => $one]);
        $this->connection(self::ITEM_TABLE)->update(self::ITEM_TABLE, ['internal_code' => 'CODE-TWO', 'crdate' => (int)strtotime('2020-01-15 12:00:00')], ['uid' => $two]);

        foreach (['list', 'compact'] as $viewMode) {
            // pages
            $this->assertListedAndCounted(['plain', 'nav'], $this->renderList($parent, self::listQuery('pages', $viewMode, ['title' => 'plain'])), 'pages', $viewMode);
            $this->assertListedAndCounted(['nav'], $this->renderList($parent, self::listQuery('pages', $viewMode, ['hidden' => '1'])), 'pages', $viewMode);
            $this->assertListedAndCounted(['scheduled'], $this->renderList($parent, self::listQuery('pages', $viewMode, ['dateRange' => ['from' => '2026-05-10', 'to' => '2026-05-10']])), 'pages', $viewMode);
            $this->assertListedAndCounted(['scheduled'], $this->renderList($parent, self::listQuery('pages', $viewMode, ['categories' => (string)$pageCategory])), 'pages', $viewMode);

            // sys_category
            $this->assertListedAndCounted(['news', 'newsletter'], $this->renderList(self::STORAGE, self::listQuery('sys_category', $viewMode, ['title' => 'news'])), 'sys_category', $viewMode);
            $catDate = $this->renderList(self::STORAGE, self::listQuery('sys_category', $viewMode, ['dateRange' => ['from' => '2026-05-01', 'to' => '2026-05-31']]));
            $this->assertListedAndCounted(['newsletter'], $catDate, 'sys_category', $viewMode);
            self::assertSame(['title', 'dateRange'], $catDate->filterIds('sys_category'), 'sys_category offers no category or hidden filter.');

            // fe_users
            $this->assertListedAndCounted(['anna', 'bert'], $this->renderList(self::STORAGE, self::listQuery('fe_users', $viewMode, ['title' => 'example'])), 'fe_users', $viewMode);
            $feDisabled = $this->renderList(self::STORAGE, self::listQuery('fe_users', $viewMode, ['hidden' => '1']));
            $this->assertListedAndCounted(['bert'], $feDisabled, 'fe_users', $viewMode);
            self::assertSame(['title', 'dateRange', 'hidden'], $feDisabled->filterIds('fe_users'), 'fe_users has no category field.');

            // ITEM_TABLE autoDefaults
            $itemPanel = $this->renderList(self::STORAGE, self::listQuery(self::ITEM_TABLE, $viewMode));
            self::assertSame(['title', 'dateRange', 'categories'], $itemPanel->filterIds(self::ITEM_TABLE), $viewMode);
            $this->assertListedAndCounted(['two'], $this->renderList(self::STORAGE, self::listQuery(self::ITEM_TABLE, $viewMode, ['title' => 'code-two'])), self::ITEM_TABLE, $viewMode);
            $this->assertListedAndCounted(['two'], $this->renderList(self::STORAGE, self::listQuery(self::ITEM_TABLE, $viewMode, ['dateRange' => ['from' => '2020-01-15', 'to' => '2020-01-15']])), self::ITEM_TABLE, $viewMode);
            $this->assertListedAndCounted(['one'], $this->renderList(self::STORAGE, self::listQuery(self::ITEM_TABLE, $viewMode, ['categories' => (string)$pageCategory])), self::ITEM_TABLE, $viewMode);
        }
    }

    #[Test]
    public function dateRangeCoversBoundaryDaysAcrossTimestampNativeDateAndDatetimeColumns(): void
    {
        $this->add(self::ITEM_TABLE, 'day-before', [
            'name' => 'a', 'stamp' => '2026-05-09 23:59:59', 'native_datetime' => '2026-05-09 23:59:59', 'native_date' => '2026-05-09',
        ]);
        $this->add(self::ITEM_TABLE, 'midnight', [
            'name' => 'b', 'stamp' => '2026-05-10 00:00:00', 'native_datetime' => '2026-05-10 00:00:00', 'native_date' => '2026-05-10', 'nullable_stamp' => '2026-05-10 09:00:00',
        ]);
        $this->add(self::ITEM_TABLE, 'afternoon', [
            'name' => 'c', 'stamp' => '2026-05-10 14:30:00', 'native_datetime' => '2026-05-10 14:30:00',
        ]);
        $this->add(self::ITEM_TABLE, 'last-second', [
            'name' => 'd', 'stamp' => '2026-05-10 23:59:59', 'native_datetime' => '2026-05-10 23:59:59',
        ]);
        $this->add(self::ITEM_TABLE, 'next-midnight', [
            'name' => 'e', 'stamp' => '2026-05-11 00:00:00', 'native_datetime' => '2026-05-11 00:00:00', 'native_date' => '2026-05-11',
        ]);
        $this->add(self::ITEM_TABLE, 'no-date', ['name' => 'f']);

        $this->configureItemFilters('byStamp,byDate,byDatetime,byNullable', implode("\n", [
            'byStamp.type = dateRange',
            'byStamp.field = stamp',
            'byDate.type = dateRange',
            'byDate.field = native_date',
            'byDatetime.type = dateRange',
            'byDatetime.field = native_datetime',
            'byNullable.type = dateRange',
            'byNullable.field = nullable_stamp',
        ]));

        foreach (['list', 'compact'] as $viewMode) {
            // Integer timestamp covers the whole end day.
            $stamp = $this->renderList(self::STORAGE, self::listQuery(self::ITEM_TABLE, $viewMode, ['byStamp' => ['from' => '2026-05-10', 'to' => '2026-05-10']]));
            $this->assertListedAndCounted(['midnight', 'afternoon', 'last-second'], $stamp, self::ITEM_TABLE, $viewMode . ' stamp');

            // Native DATE: exact day + to-only excludes NULL rows.
            $nativeDate = $this->renderList(self::STORAGE, self::listQuery(self::ITEM_TABLE, $viewMode, ['byDate' => ['from' => '2026-05-10', 'to' => '2026-05-10']]));
            $this->assertListedAndCounted(['midnight'], $nativeDate, self::ITEM_TABLE, $viewMode . ' native_date exact');
            $nativeDateUntil = $this->renderList(self::STORAGE, self::listQuery(self::ITEM_TABLE, $viewMode, ['byDate' => ['from' => '', 'to' => '2026-05-10']]));
            $this->assertListedAndCounted(['day-before', 'midnight'], $nativeDateUntil, self::ITEM_TABLE, 'A NULL date matches no range.');

            // Native DATETIME: end day includes 23:59:59, from-only starts at 00:00:00.
            $nativeDt = $this->renderList(self::STORAGE, self::listQuery(self::ITEM_TABLE, $viewMode, ['byDatetime' => ['from' => '2026-05-10', 'to' => '2026-05-10']]));
            $this->assertListed(['midnight', 'afternoon', 'last-second'], $nativeDt, self::ITEM_TABLE, $viewMode . ' native_datetime to');
            $nativeDtFrom = $this->renderList(self::STORAGE, self::listQuery(self::ITEM_TABLE, $viewMode, ['byDatetime' => ['from' => '2026-05-10', 'to' => '']]));
            $this->assertListedAndCounted(['midnight', 'afternoon', 'last-second', 'next-midnight'], $nativeDtFrom, self::ITEM_TABLE, $viewMode . ' native_datetime from');

            // Nullable timestamp: NULL never matches either bound.
            $nullUntil = $this->renderList(self::STORAGE, self::listQuery(self::ITEM_TABLE, $viewMode, ['byNullable' => ['from' => '', 'to' => '2026-12-31']]));
            $this->assertListedAndCounted(['midnight'], $nullUntil, self::ITEM_TABLE, $viewMode . ' nullable until');
            $nullFrom = $this->renderList(self::STORAGE, self::listQuery(self::ITEM_TABLE, $viewMode, ['byNullable' => ['from' => '2026-01-01', 'to' => '']]));
            $this->assertListedAndCounted(['midnight'], $nullFrom, self::ITEM_TABLE, $viewMode . ' nullable from');
        }
    }

    #[Test]
    public function selectAndBooleanFiltersMatchExactValuesAndWarnOnDynamicSelectFields(): void
    {
        $this->seedContent();
        $this->add(self::ITEM_TABLE, 'draft', ['name' => 'a', 'status' => 'draft', 'code' => '1', 'flag' => 0, 'proc_level' => 'low', 'related_page' => self::ROOT_PAGE]);
        $this->add(self::ITEM_TABLE, 'published', ['name' => 'b', 'status' => 'published', 'code' => '01', 'flag' => 1]);
        $this->add(self::ITEM_TABLE, 'archived', ['name' => 'c', 'status' => 'archived', 'code' => '100', 'flag' => 0]);
        self::assertSame(['01', '1', '100'], $this->storedValues(self::ITEM_TABLE, 'code'), 'Fixture check: codes are stored as distinct strings.');

        $this->setPageTsConfig(self::STORAGE, implode("\n", [
            'mod.web_list.filters.table.tt_content {',
            ' fields = layout',
            ' layout.type = select',
            ' layout.field = header_layout',
            '}',
            'mod.web_list.filters.table.' . self::ITEM_TABLE . ' {',
            ' fields = status,code,flag,level,related,name',
            ' status.type = select',
            ' status.field = status',
            ' code.type = select',
            ' code.field = code',
            ' flag.type = boolean',
            ' flag.field = flag',
            ' flag.trueLabel = Flagged',
            ' flag.falseLabel = Not flagged',
            ' level.type = select',
            ' level.field = proc_level',
            ' related.type = select',
            ' related.field = related_page',
            ' name.type = text',
            ' name.field = name',
            '}',
        ]));

        foreach (['list', 'compact'] as $viewMode) {
            // Static select items + exact match.
            $status = $this->renderList(self::STORAGE, self::listQuery(self::ITEM_TABLE, $viewMode, ['status' => 'published']));
            $this->assertListedAndCounted(['published'], $status, self::ITEM_TABLE, $viewMode);
            self::assertSame(
                ['' => 'Any', 'draft' => 'Draft', 'published' => 'Published', 'archived' => 'Archived'],
                $status->filterOptions(self::ITEM_TABLE, 'status'),
            );

            // Numerically equal strings ('01' vs '1') remain distinct.
            $leadingZero = $this->renderList(self::STORAGE, self::listQuery(self::ITEM_TABLE, $viewMode, ['code' => '01']));
            $this->assertListed(['published'], $leadingZero, self::ITEM_TABLE, 'Option "01" must not match "1".');

            // Custom boolean labels & exact match.
            $flagged = $this->renderList(self::STORAGE, self::listQuery(self::ITEM_TABLE, $viewMode, ['flag' => '1']));
            $this->assertListedAndCounted(['published'], $flagged, self::ITEM_TABLE, $viewMode);
            self::assertSame(['' => 'Any', '0' => 'Not flagged', '1' => 'Flagged'], $flagged->filterOptions(self::ITEM_TABLE, 'flag'));

            // String column header_layout matches numeric-looking values.
            $hundred = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['layout' => '100']));
            $this->assertListedAndCounted(['beta'], $hundred, 'tt_content', $viewMode);
            $default = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['layout' => '0']));
            $this->assertListedAndCounted(['gamma', 'delta'], $default, 'tt_content', $viewMode);
        }

        // Dynamic select fields (itemsProcFunc / foreign_table) are dropped with panel warnings and values ignored.
        $dynamic = $this->renderList(self::STORAGE, self::listQuery(self::ITEM_TABLE, 'compact', ['level' => 'high', 'related' => '999']));
        self::assertSame(['status', 'code', 'flag', 'name'], $dynamic->filterIds(self::ITEM_TABLE));
        self::assertCount(2, $dynamic->filterWarnings());
        $this->assertListedAndCounted(['draft', 'published', 'archived'], $dynamic, self::ITEM_TABLE);
    }

    /**
     * SQLite's built-in LOWER() and LIKE fold ASCII only (a documented database
     * limit); MariaDB, MySQL and PostgreSQL with a UTF-8 locale fold non-ASCII
     * letters properly.
     */
    #[Test]
    public function textFilterIsCaseInsensitiveForNonAsciiLetters(): void
    {
        if ($this->databasePlatformName() === 'SQLite') {
            self::markTestSkipped('SQLite LOWER() and LIKE fold ASCII letters only.');
        }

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

    #[Test]
    public function disablingConfigurationsUnknownTypesAndInvalidFieldsAreHandledSafely(): void
    {
        $this->seedContent();
        $this->add(self::ITEM_TABLE, 'one', ['name' => 'First']);

        $disablingConfigs = [
            'feature disabled' => ['mod.web_list.filters.enabled = 0', []],
            'table disabled' => ['mod.web_list.filters.table.tt_content.enabled = 0', []],
            'fields = none' => ['mod.web_list.filters.table.tt_content.fields = none', []],
            'single filter disabled' => ['mod.web_list.filters.table.tt_content.hidden.enabled = 0', ['title', 'dateRange', 'categories']],
            'preset disabled' => ['mod.web_list.filters.presets.hidden.enabled = 0', ['title', 'dateRange', 'categories']],
            'filter removed from fields' => ['mod.web_list.filters.table.tt_content.fields = title', ['title']],
        ];
        foreach ($disablingConfigs as $case => [$tsConfig, $expectedFilterIds]) {
            $this->setPageTsConfig(self::STORAGE, $tsConfig);
            foreach (['list', 'compact'] as $viewMode) {
                $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['hidden' => '1']));
                self::assertSame($expectedFilterIds, $list->filterIds('tt_content'), $case . ' (' . $viewMode . ')');
                $this->assertListedAndCounted(['alpha', 'beta', 'gamma', 'delta'], $list, 'tt_content', $case . ' (' . $viewMode . ')');
            }
        }

        // No empty filter panel rendered in alternative views when fields = none.
        $this->setPageTsConfig(self::STORAGE, 'mod.web_list.filters.table.tt_content.fields = none');
        foreach (['grid', 'compact', 'teaser'] as $viewMode) {
            $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode));
            self::assertSame([], $list->filterIds('tt_content'));
            self::assertFalse($list->hasFilterPanel(), 'No empty panel in ' . $viewMode);
        }

        // Unknown filter type is ignored with a warning.
        $this->setPageTsConfig(self::STORAGE, "mod.web_list.filters.table.tt_content {\n fields = title,fancy\n fancy.type = slider\n fancy.field = hidden\n}");
        foreach (['list', 'compact'] as $viewMode) {
            $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['fancy' => '1']));
            self::assertSame(['title'], $list->filterIds('tt_content'));
            self::assertCount(1, $list->filterWarnings());
            self::assertStringContainsString('slider', $list->filterWarnings()[0]);
            $this->assertListedAndCounted(['alpha', 'beta', 'gamma', 'delta'], $list, 'tt_content', $viewMode);
        }

        // Non-existent columns are skipped.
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
        foreach (['list', 'compact'] as $viewMode) {
            $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, [
                'ghostText' => 'x',
                'ghostFlag' => '1',
                'ghostDate' => ['from' => '2026-01-01', 'to' => '2026-12-31'],
                'ghostSelect' => '1',
            ]));
            self::assertSame(['title'], $list->filterIds('tt_content'));
            $this->assertListedAndCounted(['alpha', 'beta', 'gamma', 'delta'], $list, 'tt_content', $viewMode);
        }

        // Filters on uid and pid work; column-less TCA field "virtual_note" is dropped with warning.
        $this->setPageTsConfig(self::STORAGE, implode("\n", [
            'mod.web_list.filters.table.tt_content {',
            ' fields = id,parent',
            ' id.type = text',
            ' id.field = uid',
            ' parent.type = text',
            ' parent.field = pid',
            '}',
            'mod.web_list.filters.table.' . self::ITEM_TABLE . ' {',
            ' fields = note',
            ' note.type = text',
            ' note.field = virtual_note',
            '}',
        ]));
        foreach (['list', 'compact'] as $viewMode) {
            $byUid = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['id' => (string)$this->uid('tt_content', 'beta')]));
            $this->assertListed(['beta'], $byUid, 'tt_content', $viewMode);
            $byPid = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['parent' => (string)self::STORAGE]));
            $this->assertListedAndCounted(['alpha', 'beta', 'gamma', 'delta'], $byPid, 'tt_content', $viewMode);
            $otherPid = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['parent' => '99999']));
            $this->assertListedAndCounted([], $otherPid, 'tt_content', $viewMode);

            $virtual = $this->renderList(self::STORAGE, self::listQuery(self::ITEM_TABLE, $viewMode, ['note' => 'anything']));
            self::assertSame([], $virtual->filterIds(self::ITEM_TABLE));
            $this->assertListed(['one'], $virtual, self::ITEM_TABLE, $viewMode);
            self::assertCount(1, $virtual->filterWarnings());
            self::assertStringContainsString('virtual_note', $virtual->filterWarnings()[0]);
        }
    }

    #[Test]
    public function hostileFilterValuesAndMarkupAreBoundAndEscaped(): void
    {
        $this->seedContent();
        $this->add('sys_category', 'markup', ['title' => 'Bold <b>category</b> "quoted"']);

        $all = ['alpha', 'beta', 'gamma', 'delta'];
        $hostileCases = [
            'text quote' => [['title' => "' OR '1'='1"], []],
            'text stacked' => [['title' => "x'; DELETE FROM tt_content; --"], []],
            'category sub-select' => [['categories' => '0) OR (1=1'], $all],
            'category non-numeric' => [['categories' => 'abc,-5,0'], $all],
            'date quote' => [['dateRange' => ['from' => "2026-05-10' OR '1'='1", 'to' => '']], $all],
            'nested arrays' => [['title' => ['a' => ['b' => 'c']], 'hidden' => ['x' => '1']], $all],
            'boolean non-numeric' => [['hidden' => '1 OR 1=1'], $all],
        ];
        foreach ($hostileCases as $case => [$filterValues, $expected]) {
            foreach (['list', 'compact'] as $viewMode) {
                $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, $filterValues));
                $this->assertListedAndCounted($expected, $list, 'tt_content', $case . ' (' . $viewMode . ')');
            }
        }
        self::assertCount(4, $this->rawRows('tt_content', 'deleted = 0'), 'No statement smuggled in through a filter value was executed.');

        // Submitted values and category titles are escaped in the rendered panel across every view.
        $payload = '"><script>alert(1)</script>';
        foreach (['list', 'grid', 'compact', 'teaser'] as $viewMode) {
            $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, [
                'title' => $payload,
                'dateRange' => ['from' => $payload, 'to' => $payload],
            ]));
            self::assertStringNotContainsString('<script>alert(1)</script>', $list->html, $viewMode);
            self::assertStringNotContainsString('<b>category</b>', $list->html, $viewMode);
            self::assertSame([$payload], $list->attributeValues('input[name="recordFilters[tt_content][title]"]', 'value'), $viewMode);
            self::assertContains('Bold <b>category</b> "quoted"', $list->filterOptions('tt_content', 'categories'));
        }
    }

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

    private function configureItemFilters(string $filterIds, string $definitions): void
    {
        $this->setPageTsConfig(
            self::STORAGE,
            'mod.web_list.filters.table.' . self::ITEM_TABLE . " {\n fields = " . $filterIds . "\n" . $definitions . "\n}",
        );
    }
}
