<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Tests\Functional\Filter;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Webconsulting\RecordsListTypes\Service\RecordFilterConfigurationService;

/**
 * Functional tests for RecordFilterConfigurationService::getCategoryOptions():
 * sorting & translations, workspace overlay/isolation, editor category mounts &
 * permissions, and large (>1000) category sets.
 */
#[CoversClass(RecordFilterConfigurationService::class)]
final class CategoryOptionsTest extends AbstractRecordFilterTestCase
{
    #[Test]
    public function liveOptionsSortWithTranslationsFilterCorrectlyAndHideFilterWhenEmpty(): void
    {
        $this->add('tt_content', 'without', ['header' => 'Without category', 'CType' => 'text']);

        // No categories yet: category filter is omitted.
        $emptyList = $this->renderList(self::STORAGE, self::listQuery('tt_content', 'compact'));
        self::assertSame(['title', 'dateRange', 'hidden'], $emptyList->filterIds('tt_content'));

        $beta = $this->add('sys_category', 'beta', ['title' => 'Beta']);
        $alpha = $this->add('sys_category', 'alpha', ['title' => 'alpha']);
        $alphaGerman = $this->localizeRecord('sys_category', $alpha, self::GERMAN);
        $this->modifyRecord('sys_category', $alphaGerman, ['title' => 'Alpha auf Deutsch']);
        $this->add('tt_content', 'with', ['header' => 'With category', 'CType' => 'text', 'categories' => (string)$alpha]);

        self::assertSame(
            ['' => 'Any', $alpha . ',' . $alphaGerman => 'alpha (Alpha auf Deutsch)', (string)$beta => 'Beta'],
            $this->categoryOptions(),
        );

        $filtered = $this->renderList(self::STORAGE, self::listQuery('tt_content', 'compact', ['categories' => $alpha . ',' . $alphaGerman]));
        $this->assertListedAndCounted(['with'], $filtered, 'tt_content');
        self::assertSame('alpha (Alpha auf Deutsch)', $filtered->text('.recordlist-category-filter__toggle'));
    }

    #[Test]
    public function workspaceCategoriesOverlayTitlesIsolateOtherWorkspacesAndDoNotDuplicateDeleted(): void
    {
        $renamed = $this->add('sys_category', 'renamed', ['title' => 'Budget']);
        $doomed = $this->add('sys_category', 'doomed', ['title' => 'Doomed']);
        $this->add('tt_content', 'content', ['header' => 'Content', 'CType' => 'text', 'categories' => (string)$renamed]);

        $this->switchWorkspace(self::WORKSPACE);
        $this->modifyRecord('sys_category', $renamed, ['title' => 'Budget 2027 (draft)']);
        $this->deleteRecord('sys_category', $doomed);

        $this->switchWorkspace(self::OTHER_WORKSPACE);
        $this->add('sys_category', 'other', ['title' => 'Unannounced product']);

        // LIVE sees live titles once and nothing from OTHER_WORKSPACE.
        $this->switchWorkspace(self::LIVE);
        self::assertSame(['Budget', 'Doomed'], $this->categoryOptionLabels());

        // WORKSPACE sees overlaid title keyed by live uid, excludes OTHER_WORKSPACE, and omits deleted placeholder duplicates.
        $this->switchWorkspace(self::WORKSPACE);
        $wsOptions = array_diff_key($this->categoryOptions(), ['' => true]);
        self::assertSame('Budget 2027 (draft)', $wsOptions[(string)$renamed] ?? null);
        self::assertNotContains('Unannounced product', array_values($wsOptions));
        self::assertSame(array_values(array_unique(array_values($wsOptions))), array_values($wsOptions));
    }

    #[Test]
    public function editorCategoryMountsPagePermissionsExcludeGrantsAndSubmittedDisallowedUidsAreEnforced(): void
    {
        $mounted = $this->add('sys_category', 'mounted', ['title' => 'Marketing']);
        $this->add('sys_category', 'child', ['title' => 'Marketing campaigns', 'parent' => $mounted]);
        $unmounted = $this->add('sys_category', 'unmounted', ['title' => 'Human resources']);
        $restricted = $this->add('sys_category', 'restricted', ['title' => 'Restructuring plan'], self::RESTRICTED_STORAGE);

        $this->switchWorkspace(self::OTHER_WORKSPACE);
        $otherWsCategory = $this->add('sys_category', 'other-ws', ['title' => 'Other workspace']);
        $this->switchWorkspace(self::LIVE);

        $this->add('tt_content', 'with-unmounted', ['header' => 'With unmounted', 'CType' => 'text', 'categories' => (string)$unmounted]);
        $this->add('tt_content', 'with-restricted', ['header' => 'With restricted', 'CType' => 'text', 'categories' => (string)$restricted]);
        $this->add('tt_content', 'plain', ['header' => 'Plain', 'CType' => 'text']);

        // 1. Without tt_content:categories exclude grant: filter is neither offered nor applied.
        $this->logIn(self::EDITOR);
        $withoutFieldGrant = $this->renderList(self::STORAGE, self::listQuery('tt_content', 'compact', ['categories' => (string)$unmounted]));
        self::assertNotContains('categories', $withoutFieldGrant->filterIds('tt_content'));
        self::assertSame([], $withoutFieldGrant->filterWarnings());
        $this->assertListedAndCounted(['with-unmounted', 'with-restricted', 'plain'], $withoutFieldGrant, 'tt_content');

        // 2. With tt_content:categories grant but no category mount: unreadable page categories are still excluded.
        $this->connection('be_groups')->update('be_groups', ['non_exclude_fields' => 'tt_content:categories'], ['uid' => 1]);
        $this->logIn(self::EDITOR);
        self::assertSame(['Human resources', 'Marketing', 'Marketing campaigns'], $this->categoryOptionLabels());

        // 3. With a category mount: only mounted branch is offered, and submitting unmounted/restricted/other-ws uids is ignored.
        $this->connection('be_groups')->update(
            'be_groups',
            ['category_perms' => (string)$mounted, 'non_exclude_fields' => 'tt_content:categories'],
            ['uid' => 1],
        );
        $this->logIn(self::EDITOR);
        self::assertSame(['Marketing', 'Marketing campaigns'], $this->categoryOptionLabels());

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

    /**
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
