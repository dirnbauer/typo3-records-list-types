<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Tests\Functional\Filter;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Webconsulting\RecordsListTypes\Service\RecordFilterConfigurationService;
use Webconsulting\RecordsListTypes\Service\RecordFilterQueryService;

/**
 * H8: a filter must not reveal data the backend user may not read.
 *
 * The editor of these tests may list and edit tt_content on the storage page
 * but has no access to the exclude fields "header_layout", "date" and
 * "subheader" (be_groups.non_exclude_fields), so core neither shows nor lets
 * them edit those fields.
 */
#[CoversClass(RecordFilterConfigurationService::class)]
#[CoversClass(RecordFilterQueryService::class)]
final class FilterPermissionTest extends AbstractRecordFilterTestCase
{
    private const string FILTERS_ON_EXCLUDE_FIELDS = <<<'TSCONFIG'
        mod.web_list.filters.table.tt_content {
            fields = title,layout,dateRange,sub
            layout.type = select
            layout.field = header_layout
            sub.type = text
            sub.field = subheader
        }
        TSCONFIG;

    #[Test]
    #[DataProvider('viewModes')]
    public function filtersOnExcludeFieldsWithoutPermissionAreNotOffered(string $viewMode): void
    {
        $this->seedSecrets();
        $this->logInEditorWithoutExcludeFields();

        $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode));

        self::assertSame(
            ['title'],
            $list->filterIds('tt_content'),
            'Only the header filter works on a field the editor may read.',
        );
    }

    /**
     * @param array<string, mixed> $filter
     */
    #[Test]
    #[DataProvider('oracleFilters')]
    public function filtersOnExcludeFieldsWithoutPermissionAreNotApplied(array $filter, string $viewMode): void
    {
        $this->seedSecrets();
        $this->logInEditorWithoutExcludeFields();

        $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, $filter));

        $this->assertListed(
            ['secret', 'plain'],
            $list,
            'tt_content',
            'The list narrows down to the record whose hidden field value matches, although the editor may not read that field.',
        );
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function oracleFilters(): iterable
    {
        foreach (['list', 'compact'] as $viewMode) {
            yield 'select on header_layout, ' . $viewMode => [['layout' => '100'], $viewMode];
            yield 'date range on date, ' . $viewMode => [['dateRange' => ['from' => '2026-05-10', 'to' => '2026-05-10']], $viewMode];
            yield 'text on subheader, ' . $viewMode => [['sub' => 'takeover'], $viewMode];
        }
    }

    #[Test]
    #[DataProvider('viewModes')]
    public function defaultTextFilterDoesNotSearchExcludeFieldsTheEditorMayNotRead(string $viewMode): void
    {
        $this->seedSecrets('');
        $this->logInEditorWithoutExcludeFields();

        $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['title' => 'takeover']));

        $this->assertListed([], $list, 'tt_content', '"takeover" only occurs in the subheader of "secret".');
    }

    #[Test]
    #[DataProvider('viewModes')]
    public function filtersDroppedForMissingPermissionsEmitNoWarningAndNoEmptyPanel(string $viewMode): void
    {
        $this->seedSecrets("mod.web_list.filters.table.tt_content {\n fields = layout,sub\n layout.type = select\n layout.field = header_layout\n sub.type = text\n sub.field = subheader\n}");
        $this->logInEditorWithoutExcludeFields();

        $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode));

        self::assertSame([], $list->filterIds('tt_content'));
        self::assertSame([], $list->filterWarnings());
        self::assertFalse($list->hasFilterPanel(), 'Dropping filters for missing permissions must neither show warnings nor render an empty panel.');
    }

    /**
     * Baseline for H8: core's own search box is the same kind of oracle for
     * text-like fields. DatabaseRecordList::makeSearchConstraints() searches
     * every searchable field of the table without a field permission check.
     */
    #[Test]
    public function coreSearchAlsoFindsRecordsThroughExcludeFieldsTheEditorMayNotRead(): void
    {
        $this->seedSecrets();
        $this->logInEditorWithoutExcludeFields();

        $list = $this->renderList(self::STORAGE, ['table' => 'tt_content', 'displayMode' => 'list', 'searchTerm' => 'takeover']);

        $this->assertListedAndCounted(['secret'], $list, 'tt_content');
    }

    /**
     * Baseline for H8: what core's search cannot do. Select values and
     * date ranges are not searchable, so the select and dateRange filters
     * open a way to read those fields that core does not have.
     */
    #[Test]
    public function coreSearchDoesNotMatchSelectValuesOrDates(): void
    {
        $this->seedSecrets();
        $this->logInEditorWithoutExcludeFields();

        $byLayout = $this->renderList(self::STORAGE, ['table' => 'tt_content', 'displayMode' => 'list', 'searchTerm' => '100']);
        $this->assertListed([], $byLayout, 'tt_content', 'header_layout = "100" is not found by searching for 100.');

        $byDate = $this->renderList(self::STORAGE, ['table' => 'tt_content', 'displayMode' => 'list', 'searchTerm' => '2026-05-10']);
        $this->assertListed([], $byDate, 'tt_content', 'A date is not found by searching for its ISO representation.');
    }

    #[Test]
    #[DataProvider('viewModes')]
    public function editorWithFieldPermissionCanUseTheFilters(string $viewMode): void
    {
        $this->seedSecrets();
        $editor = $this->logIn(self::EDITOR);
        $editor->groupData['non_exclude_fields'] = 'tt_content:header_layout,tt_content:date,tt_content:subheader';

        $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['layout' => '100']));

        self::assertSame(['title', 'layout', 'dateRange', 'sub'], $list->filterIds('tt_content'));
        $this->assertListedAndCounted(['secret'], $list, 'tt_content');
    }

    #[Test]
    #[DataProvider('viewModes')]
    public function filterNeverListsRecordsOfATableTheEditorMayNotSelect(string $viewMode): void
    {
        $this->seedSecrets();
        $editor = $this->logIn(self::EDITOR);
        $editor->groupData['tables_select'] = 'pages';

        $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['title' => 'record']));

        $this->assertListed([], $list, 'tt_content');
        self::assertFalse($list->hasTable('tt_content'));
    }

    #[Test]
    #[DataProvider('viewModes')]
    public function filterNeverListsRecordsOfAPageTheEditorMayNotRead(string $viewMode): void
    {
        $this->add('tt_content', 'restricted', ['header' => 'Record on restricted page', 'CType' => 'text'], self::RESTRICTED_STORAGE);
        $this->logIn(self::EDITOR);

        $list = $this->renderList(self::RESTRICTED_STORAGE, self::listQuery('tt_content', $viewMode, ['title' => 'record']));

        $this->assertListed([], $list, 'tt_content');
        self::assertStringNotContainsString('Record on restricted page', $list->html);
        self::assertFalse($list->hasFilterPanel(), 'Inaccessible pages must not render the native filter panel.');
    }

    #[Test]
    public function nativeFilterPanelIsNotRenderedForNonAdminOnRootPage(): void
    {
        $this->logIn(self::EDITOR);

        $list = $this->renderList(0, self::listQuery('tt_content', 'list'));

        self::assertFalse($list->hasFilterPanel(), 'Page 0 is not accessible for a non-admin and must not render the native filter panel.');
    }

    #[Test]
    #[DataProvider('viewModes')]
    public function filterNarrowsASearchFromTheRootForAnEditor(string $viewMode): void
    {
        $this->add('tt_content', 'one', ['header' => 'Needle one', 'CType' => 'text'], self::STORAGE);
        $this->add('tt_content', 'two', ['header' => 'Needle two', 'CType' => 'text'], self::STORAGE);
        $this->add('tt_content', 'restricted', ['header' => 'Needle one on restricted page', 'CType' => 'text'], self::RESTRICTED_STORAGE);
        $this->logIn(self::EDITOR);
        $search = ['searchTerm' => 'needle', 'search_levels' => '4'];

        $unfiltered = $this->renderList(0, self::listQuery('tt_content', $viewMode, [], $search));
        $this->assertListed(['one', 'two'], $unfiltered, 'tt_content', 'The search from the root lists what the editor may read.');

        $filtered = $this->renderList(0, self::listQuery('tt_content', $viewMode, ['title' => 'one'], $search));
        $this->assertListed(['one'], $filtered, 'tt_content', 'A filter that is shown as active must narrow the list.');
        self::assertTrue($filtered->hasFilterPanel(), 'Where the list is shown, its filter panel is shown.');
    }

    #[Test]
    #[DataProvider('viewModes')]
    public function filterWithSearchLevelsStaysInsideReadablePages(string $viewMode): void
    {
        $this->add('tt_content', 'readable', ['header' => 'Needle readable', 'CType' => 'text'], self::STORAGE);
        $this->add('tt_content', 'sub', ['header' => 'Needle on subpage', 'CType' => 'text'], self::SUB_STORAGE);
        $this->add('tt_content', 'restricted', ['header' => 'Needle on restricted page', 'CType' => 'text'], self::RESTRICTED_STORAGE);
        $this->logIn(self::EDITOR);

        $list = $this->renderList(self::ROOT_PAGE, self::listQuery('tt_content', $viewMode, ['title' => 'needle'], [
            'searchTerm' => 'needle',
            'search_levels' => '4',
        ]));

        $this->assertListed(['readable', 'sub'], $list, 'tt_content');
    }

    // ------------------------------------------------------------------
    // Fixtures
    // ------------------------------------------------------------------

    /**
     * Two content elements that only differ in fields the editor cannot see.
     */
    private function seedSecrets(string $tsConfig = self::FILTERS_ON_EXCLUDE_FIELDS): void
    {
        $this->setPageTsConfig(self::STORAGE, $tsConfig);
        $this->add('tt_content', 'secret', [
            'header' => 'Record one', 'CType' => 'text', 'subheader' => 'Takeover bid', 'header_layout' => '100', 'date' => '2026-05-10 00:00:00',
        ]);
        $this->add('tt_content', 'plain', [
            'header' => 'Record two', 'CType' => 'text', 'subheader' => '', 'header_layout' => '0', 'date' => '2026-01-01 00:00:00',
        ]);
    }

    private function logInEditorWithoutExcludeFields(): void
    {
        $editor = $this->logIn(self::EDITOR);
        foreach (['header_layout', 'date', 'subheader'] as $field) {
            self::assertFalse(
                $editor->check('non_exclude_fields', 'tt_content:' . $field),
                'Fixture check: the editor has no access to tt_content.' . $field,
            );
        }
        self::assertTrue($editor->check('tables_select', 'tt_content'), 'Fixture check: the editor may list tt_content.');
    }
}
