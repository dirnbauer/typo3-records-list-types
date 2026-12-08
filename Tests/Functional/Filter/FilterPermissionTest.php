<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Tests\Functional\Filter;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Webconsulting\RecordsListTypes\Service\RecordFilterConfigurationService;
use Webconsulting\RecordsListTypes\Service\RecordFilterQueryService;

/**
 * Security tests ensuring native filters never leak records or field values
 * the backend user may not read (exclude fields, tables_select, page perms,
 * root page 0, and recursive search levels).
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
    public function excludeFieldFiltersAreHiddenAndRefusedWithoutGrantAndWorkWhenGranted(): void
    {
        $this->seedSecrets();
        $editor = $this->logInEditorWithoutExcludeFields();

        $oracleFilters = [
            'select on header_layout' => ['layout' => '100'],
            'date range on date' => ['dateRange' => ['from' => '2026-05-10', 'to' => '2026-05-10']],
            'text on subheader' => ['sub' => 'takeover'],
        ];

        foreach (['list', 'compact'] as $viewMode) {
            $panel = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode));
            self::assertSame(['title'], $panel->filterIds('tt_content'), $viewMode . ': only readable header filter offered.');

            foreach ($oracleFilters as $label => $filter) {
                $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, $filter));
                $this->assertListed(['secret', 'plain'], $list, 'tt_content', $viewMode . ' / ' . $label . ' must not narrow list.');
            }
        }

        // Default shipped "title" filter must not search exclude field "subheader".
        $this->setPageTsConfig(self::STORAGE, '');
        foreach (['list', 'compact'] as $viewMode) {
            $defaultSearch = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['title' => 'takeover']));
            $this->assertListed([], $defaultSearch, 'tt_content', $viewMode . ': default title filter skips unreadable subheader.');
        }

        // When all configured filters are dropped for missing permissions: no warnings and no empty panel.
        $this->setPageTsConfig(self::STORAGE, "mod.web_list.filters.table.tt_content {\n fields = layout,sub\n layout.type = select\n layout.field = header_layout\n sub.type = text\n sub.field = subheader\n}");
        foreach (['list', 'compact'] as $viewMode) {
            $dropped = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode));
            self::assertSame([], $dropped->filterIds('tt_content'));
            self::assertSame([], $dropped->filterWarnings());
            self::assertFalse($dropped->hasFilterPanel(), $viewMode . ': no empty panel when all filters dropped for permissions.');
        }

        // Granting the exclude fields enables all filters cleanly.
        $this->setPageTsConfig(self::STORAGE, self::FILTERS_ON_EXCLUDE_FIELDS);
        $editor->groupData['non_exclude_fields'] = 'tt_content:header_layout,tt_content:date,tt_content:subheader';
        foreach (['list', 'compact'] as $viewMode) {
            $granted = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['layout' => '100']));
            self::assertSame(['title', 'layout', 'dateRange', 'sub'], $granted->filterIds('tt_content'));
            $this->assertListedAndCounted(['secret'], $granted, 'tt_content');
        }
    }

    #[Test]
    public function tableSelectRestrictedPageAndRootPageAccessAreEnforced(): void
    {
        $this->seedSecrets('');
        $this->add('tt_content', 'restricted', ['header' => 'Record on restricted page', 'CType' => 'text'], self::RESTRICTED_STORAGE);
        $editor = $this->logIn(self::EDITOR);

        // 1. Restricted page: no records and no filter panel in classic or alternative views.
        foreach (['list', 'grid'] as $viewMode) {
            $restricted = $this->renderList(self::RESTRICTED_STORAGE, self::listQuery('tt_content', $viewMode, ['title' => 'record']));
            $this->assertListed([], $restricted, 'tt_content');
            self::assertStringNotContainsString('Record on restricted page', $restricted->html);
            self::assertFalse($restricted->hasFilterPanel(), $viewMode . ': inaccessible page renders no filter panel.');
        }

        // 2. Non-admin on root page 0 without search: no filter panel.
        self::assertFalse($this->renderList(0, self::listQuery('tt_content', 'list'))->hasFilterPanel());

        // 3. Missing tables_select: table is neither rendered nor leaked via filters.
        $editor->groupData['tables_select'] = 'pages';
        foreach (['list', 'grid'] as $viewMode) {
            $denied = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['title' => 'record']));
            $this->assertListed([], $denied, 'tt_content');
            self::assertFalse($denied->hasTable('tt_content'));
        }
    }

    #[Test]
    public function rootAndRecursiveSearchesWithFiltersStayInsideReadablePages(): void
    {
        $this->add('tt_content', 'one', ['header' => 'Needle one', 'CType' => 'text'], self::STORAGE);
        $this->add('tt_content', 'two', ['header' => 'Needle two', 'CType' => 'text'], self::STORAGE);
        $this->add('tt_content', 'sub', ['header' => 'Needle on subpage', 'CType' => 'text'], self::SUB_STORAGE);
        $this->add('tt_content', 'restricted', ['header' => 'Needle one on restricted page', 'CType' => 'text'], self::RESTRICTED_STORAGE);
        $this->logIn(self::EDITOR);

        $search = ['searchTerm' => 'needle', 'search_levels' => '4'];
        foreach (['list', 'grid'] as $viewMode) {
            $unfilteredRoot = $this->renderList(0, self::listQuery('tt_content', $viewMode, [], $search));
            $this->assertListed(['one', 'two', 'sub'], $unfilteredRoot, 'tt_content', $viewMode . ': root search excludes restricted page.');

            $filteredRoot = $this->renderList(0, self::listQuery('tt_content', $viewMode, ['title' => 'one'], $search));
            $this->assertListed(['one'], $filteredRoot, 'tt_content', $viewMode . ': filter narrows editor root search.');
            self::assertTrue($filteredRoot->hasFilterPanel());

            $recursive = $this->renderList(self::ROOT_PAGE, self::listQuery('tt_content', $viewMode, ['title' => 'needle'], $search));
            $this->assertListed(['one', 'two', 'sub'], $recursive, 'tt_content', $viewMode . ': recursive search respects readable subtree.');
        }
    }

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

    private function logInEditorWithoutExcludeFields(): \TYPO3\CMS\Core\Authentication\BackendUserAuthentication
    {
        $editor = $this->logIn(self::EDITOR);
        foreach (['header_layout', 'date', 'subheader'] as $field) {
            self::assertFalse(
                $editor->check('non_exclude_fields', 'tt_content:' . $field),
                'Fixture check: the editor has no access to tt_content.' . $field,
            );
        }
        self::assertTrue($editor->check('tables_select', 'tt_content'), 'Fixture check: the editor may list tt_content.');

        return $editor;
    }
}
