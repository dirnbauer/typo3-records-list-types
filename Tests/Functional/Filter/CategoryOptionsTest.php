<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Tests\Functional\Filter;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Webconsulting\RecordsListTypes\Service\RecordFilterConfigurationService;

/**
 * H3: the options of the category filter, built by
 * RecordFilterConfigurationService::getCategoryOptions().
 *
 * The query behind them removes all restrictions and re-adds only the
 * DeletedRestriction (Classes/Service/RecordFilterConfigurationService.php:146-159).
 * sys_category is workspace-aware, so every workspace version, delete
 * placeholder and new workspace record of any workspace is a row of its own
 * for that query, and nothing ties the result to what the user may read.
 */
#[CoversClass(RecordFilterConfigurationService::class)]
final class CategoryOptionsTest extends AbstractRecordFilterTestCase
{
    #[Test]
    public function optionsAreTheLiveCategoriesSortedByTitleWithTranslationsInBrackets(): void
    {
        $beta = $this->add('sys_category', 'beta', ['title' => 'Beta']);
        $alpha = $this->add('sys_category', 'alpha', ['title' => 'alpha']);
        $alphaGerman = $this->localizeRecord('sys_category', $alpha, self::GERMAN);
        $this->modifyRecord('sys_category', $alphaGerman, ['title' => 'Alpha auf Deutsch']);
        $this->add('tt_content', 'content', ['header' => 'Content', 'CType' => 'text']);

        self::assertSame(
            ['' => 'Any', $alpha . ',' . $alphaGerman => 'alpha (Alpha auf Deutsch)', (string)$beta => 'Beta'],
            $this->categoryOptions(),
        );
    }

    #[Test]
    public function optionOfATranslatedCategoryFiltersByTheDefaultLanguageCategory(): void
    {
        $category = $this->add('sys_category', 'category', ['title' => 'Category']);
        $german = $this->localizeRecord('sys_category', $category, self::GERMAN);
        $this->add('tt_content', 'with', ['header' => 'With category', 'CType' => 'text', 'categories' => (string)$category]);
        $this->add('tt_content', 'without', ['header' => 'Without category', 'CType' => 'text']);

        $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', 'compact', ['categories' => $category . ',' . $german]));

        $this->assertListedAndCounted(['with'], $list, 'tt_content');
        self::assertSame(
            'Category (Category)',
            $list->text('.recordlist-category-filter__toggle'),
            'The submitted option is shown as selected.',
        );
    }

    #[Test]
    public function categoryFilterIsNotOfferedAsLongAsNoCategoryExists(): void
    {
        $this->add('tt_content', 'content', ['header' => 'Content', 'CType' => 'text']);

        $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', 'compact'));

        self::assertSame(['title', 'dateRange', 'hidden'], $list->filterIds('tt_content'));
    }

    /**
     * H3, confirmed: the workspace version of a renamed category is a second
     * default-language row, so its draft title is offered in LIVE (and in
     * every other workspace) next to the live title.
     */
    #[Test]
    #[Group('filter-defect')]
    public function categoryRenamedInAWorkspaceIsOfferedInLiveWithItsLiveTitleOnly(): void
    {
        $this->seedCategoryRenamedInWorkspace();

        self::assertSame(['Budget'], $this->categoryOptionLabels(), 'Options in LIVE.');
    }

    /**
     * H3, confirmed: inside the workspace the category shows up twice, once
     * with the live title and once with the draft title. The draft option
     * carries the uid of the version row, which no relation points to, so
     * selecting it matches nothing.
     */
    #[Test]
    #[Group('filter-defect')]
    public function categoryRenamedInAWorkspaceIsOfferedOnceWithItsWorkspaceTitleInThatWorkspace(): void
    {
        $category = $this->seedCategoryRenamedInWorkspace();
        $this->switchWorkspace(self::WORKSPACE);

        self::assertSame(
            [(string)$category => 'Budget 2027 (confidential draft)'],
            array_diff_key($this->categoryOptions(), ['' => true]),
            'Options in workspace 1, as value => label. The value must stay the live uid, which the relations use.',
        );
    }

    /**
     * H3, confirmed: a category that only exists as a new record of another
     * workspace is offered everywhere by its title.
     */
    #[Test]
    #[Group('filter-defect')]
    public function categoryCreatedInAnotherWorkspaceIsNotOffered(): void
    {
        $this->add('sys_category', 'live', ['title' => 'Public']);
        $this->add('tt_content', 'content', ['header' => 'Content', 'CType' => 'text']);
        $this->switchWorkspace(self::OTHER_WORKSPACE);
        $this->add('sys_category', 'other', ['title' => 'Unannounced product']);

        $this->switchWorkspace(self::LIVE);
        $live = $this->categoryOptionLabels();
        $this->switchWorkspace(self::WORKSPACE);
        $workspace = $this->categoryOptionLabels();

        self::assertSame(
            ['LIVE' => ['Public'], 'workspace 1' => ['Public']],
            ['LIVE' => $live, 'workspace 1' => $workspace],
            'The category "Unannounced product" exists in workspace 2 only.',
        );
    }

    /**
     * H3, confirmed: deleting a category in a workspace creates a delete
     * placeholder, which is offered as a duplicate of the live category in
     * every workspace including LIVE.
     */
    #[Test]
    #[Group('filter-defect')]
    public function categoryDeletedInAWorkspaceIsNotOfferedTwice(): void
    {
        $category = $this->add('sys_category', 'category', ['title' => 'Doomed']);
        $this->add('tt_content', 'content', ['header' => 'Content', 'CType' => 'text']);
        $this->switchWorkspace(self::WORKSPACE);
        $this->deleteRecord('sys_category', $category);
        $this->switchWorkspace(self::LIVE);

        self::assertSame(['Doomed'], $this->categoryOptionLabels(), 'Options in LIVE.');
    }

    /**
     * H3, confirmed: category mounts (be_groups.category_perms) limit which
     * categories an editor can pick in a record, but not which ones the
     * filter lists.
     */
    #[Test]
    #[Group('filter-defect')]
    public function editorWithCategoryMountIsOnlyOfferedMountedCategories(): void
    {
        $mounted = $this->add('sys_category', 'mounted', ['title' => 'Marketing']);
        $this->add('sys_category', 'child', ['title' => 'Marketing campaigns', 'parent' => $mounted]);
        $this->add('sys_category', 'foreign', ['title' => 'Human resources']);
        $this->add('tt_content', 'content', ['header' => 'Content', 'CType' => 'text']);
        $this->connection('be_groups')->update('be_groups', ['category_perms' => (string)$mounted], ['uid' => 1]);
        $editor = $this->logIn(self::EDITOR);
        self::assertSame([(string)$mounted], array_values($editor->getCategoryMountPoints()), 'Fixture check: the editor has one category mount.');

        self::assertSame(
            ['Marketing', 'Marketing campaigns'],
            $this->categoryOptionLabels(),
            'The editor may only work with the mounted category and its children.',
        );
    }

    /**
     * H3, confirmed: categories stored on a page the editor cannot read are
     * offered by title.
     */
    #[Test]
    #[Group('filter-defect')]
    public function editorIsNotOfferedCategoriesFromPagesWithoutReadAccess(): void
    {
        $this->add('sys_category', 'readable', ['title' => 'Readable']);
        $this->add('sys_category', 'restricted', ['title' => 'Restructuring plan'], self::RESTRICTED_STORAGE);
        $this->add('tt_content', 'content', ['header' => 'Content', 'CType' => 'text']);
        $editor = $this->logIn(self::EDITOR);
        self::assertFalse(
            $editor->doesUserHaveAccess($this->rawRows('pages', 'uid = ' . self::RESTRICTED_STORAGE)[0], 1),
            'Fixture check: the editor cannot read the restricted page.',
        );

        self::assertSame(['Readable'], $this->categoryOptionLabels());
    }

    /**
     * H3, confirmed: the option query is capped with setMaxResults(1000)
     * (Classes/Service/RecordFilterConfigurationService.php:157) after being
     * ordered by l10n_parent, sys_language_uid, title. From the 1001st
     * default-language category on, options are missing without any notice;
     * translations sort last and disappear first.
     */
    #[Test]
    #[Group('filter-defect')]
    public function everyCategoryIsOfferedWhenThereAreMoreThanAThousand(): void
    {
        $rows = [];
        foreach (range(1, 1001) as $number) {
            $rows[] = [self::STORAGE, sprintf('Category %04d', $number)];
        }
        $this->connection('sys_category')->bulkInsert('sys_category', $rows, ['pid', 'title']);
        $this->add('tt_content', 'content', ['header' => 'Content', 'CType' => 'text']);

        $labels = $this->categoryOptionLabels();

        self::assertSame(
            [1001, 'Category 1001'],
            [count($labels), $labels[array_key_last($labels)] ?? null],
            'Number of offered categories and the last one of 1001.',
        );
    }

    // ------------------------------------------------------------------
    // Fixtures and helpers
    // ------------------------------------------------------------------

    private function seedCategoryRenamedInWorkspace(): int
    {
        $category = $this->add('sys_category', 'category', ['title' => 'Budget']);
        $this->add('tt_content', 'content', ['header' => 'Content', 'CType' => 'text', 'categories' => (string)$category]);
        $this->switchWorkspace(self::WORKSPACE);
        $this->modifyRecord('sys_category', $category, ['title' => 'Budget 2027 (confidential draft)']);
        $this->switchWorkspace(self::LIVE);

        return $category;
    }

    /**
     * Options of the category filter of tt_content as value => label.
     *
     * @return array<string, string>
     */
    private function categoryOptions(): array
    {
        return $this->renderList(self::STORAGE, self::listQuery('tt_content', 'compact'))->filterOptions('tt_content', 'categories');
    }

    /**
     * @return list<string>
     */
    private function categoryOptionLabels(): array
    {
        $options = $this->categoryOptions();
        unset($options['']);

        return array_values($options);
    }
}
