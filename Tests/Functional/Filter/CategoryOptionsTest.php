<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Tests\Functional\Filter;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Webconsulting\RecordsListTypes\Service\RecordFilterConfigurationService;

/**
 * The options of the category filter, built by
 * RecordFilterConfigurationService::getCategoryOptions().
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

    #[Test]
    public function categoryRenamedInAWorkspaceIsOfferedInLiveWithItsLiveTitleOnly(): void
    {
        $this->seedCategoryRenamedInWorkspace();

        self::assertSame(['Budget'], $this->categoryOptionLabels(), 'Options in LIVE.');
    }

    #[Test]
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

    #[Test]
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

    #[Test]
    public function categoryDeletedInAWorkspaceIsNotOfferedTwice(): void
    {
        $category = $this->add('sys_category', 'category', ['title' => 'Doomed']);
        $this->add('tt_content', 'content', ['header' => 'Content', 'CType' => 'text']);
        $this->switchWorkspace(self::WORKSPACE);
        $this->deleteRecord('sys_category', $category);
        $this->switchWorkspace(self::LIVE);

        self::assertSame(['Doomed'], $this->categoryOptionLabels(), 'Options in LIVE.');
    }

    #[Test]
    public function editorWithCategoryMountIsOnlyOfferedMountedCategories(): void
    {
        $mounted = $this->add('sys_category', 'mounted', ['title' => 'Marketing']);
        $this->add('sys_category', 'child', ['title' => 'Marketing campaigns', 'parent' => $mounted]);
        $this->add('sys_category', 'foreign', ['title' => 'Human resources']);
        $this->add('tt_content', 'content', ['header' => 'Content', 'CType' => 'text']);
        $this->connection('be_groups')->update(
            'be_groups',
            ['category_perms' => (string)$mounted, 'non_exclude_fields' => 'tt_content:categories'],
            ['uid' => 1],
        );
        $editor = $this->logIn(self::EDITOR);
        self::assertSame([(string)$mounted], array_values($editor->getCategoryMountPoints()), 'Fixture check: the editor has one category mount.');

        self::assertSame(
            ['Marketing', 'Marketing campaigns'],
            $this->categoryOptionLabels(),
            'The editor may only work with the mounted category and its children.',
        );
    }

    #[Test]
    public function editorIsNotOfferedCategoriesFromPagesWithoutReadAccess(): void
    {
        $this->add('sys_category', 'readable', ['title' => 'Readable']);
        $this->add('sys_category', 'restricted', ['title' => 'Restructuring plan'], self::RESTRICTED_STORAGE);
        $this->add('tt_content', 'content', ['header' => 'Content', 'CType' => 'text']);
        $this->connection('be_groups')->update('be_groups', ['non_exclude_fields' => 'tt_content:categories'], ['uid' => 1]);
        $editor = $this->logIn(self::EDITOR);
        self::assertFalse(
            $editor->doesUserHaveAccess($this->rawRows('pages', 'uid = ' . self::RESTRICTED_STORAGE)[0], 1),
            'Fixture check: the editor cannot read the restricted page.',
        );

        self::assertSame(['Readable'], $this->categoryOptionLabels());
    }

    #[Test]
    public function editorWithoutCategoryFieldPermissionIsNotOfferedTheCategoryFilter(): void
    {
        $category = $this->add('sys_category', 'readable', ['title' => 'Readable']);
        $this->add('tt_content', 'tagged', ['header' => 'Tagged', 'CType' => 'text', 'categories' => (string)$category]);
        $this->add('tt_content', 'plain', ['header' => 'Plain', 'CType' => 'text']);
        $this->logIn(self::EDITOR);

        $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', 'compact', ['categories' => (string)$category]));

        self::assertNotContains('categories', $list->filterIds('tt_content'));
        self::assertSame([], $list->filterWarnings());
        $this->assertListedAndCounted(['tagged', 'plain'], $list, 'tt_content');
    }

    #[Test]
    public function submittedDisallowedCategoryUidIsIgnored(): void
    {
        $mounted = $this->add('sys_category', 'mounted', ['title' => 'Mounted']);
        $unmounted = $this->add('sys_category', 'unmounted', ['title' => 'Unmounted']);
        $restricted = $this->add('sys_category', 'restricted', ['title' => 'Restricted'], self::RESTRICTED_STORAGE);
        $this->switchWorkspace(self::OTHER_WORKSPACE);
        $otherWsCategory = $this->add('sys_category', 'other-ws', ['title' => 'Other workspace']);
        $this->switchWorkspace(self::LIVE);

        $this->add('tt_content', 'with-unmounted', ['header' => 'With unmounted', 'CType' => 'text', 'categories' => (string)$unmounted]);
        $this->add('tt_content', 'with-restricted', ['header' => 'With restricted', 'CType' => 'text', 'categories' => (string)$restricted]);
        $this->add('tt_content', 'plain', ['header' => 'Plain', 'CType' => 'text']);

        $this->connection('be_groups')->update(
            'be_groups',
            ['category_perms' => (string)$mounted, 'non_exclude_fields' => 'tt_content:categories'],
            ['uid' => 1],
        );
        $this->logIn(self::EDITOR);

        foreach (['unmounted' => $unmounted, 'restricted' => $restricted, 'other-ws' => $otherWsCategory] as $label => $disallowedUid) {
            $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', 'compact', ['categories' => (string)$disallowedUid]));
            $this->assertListedAndCounted(
                ['with-unmounted', 'with-restricted', 'plain'],
                $list,
                'tt_content',
                'Submitting disallowed category "' . $label . '" must not narrow the list.',
            );
        }
    }

    #[Test]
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
