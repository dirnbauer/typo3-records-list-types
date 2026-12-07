<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Tests\Functional\Filter;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Webconsulting\RecordsListTypes\Controller\RecordListController;
use Webconsulting\RecordsListTypes\RecordList\AlternativeDatabaseRecordList;

/**
 * The search box inside a workspace for the alternative views.
 *
 * AlternativeDatabaseRecordList evaluates Core's direct search constraints
 * against overlaid workspace rows in SQL, evaluates connected translations
 * separately at the outer level, and matches numeric search terms against
 * shownUid.
 */
#[CoversClass(AlternativeDatabaseRecordList::class)]
#[CoversClass(RecordListController::class)]
final class WorkspaceSearchTest extends AbstractRecordFilterTestCase
{
    #[Test]
    #[DataProvider('alternativeViewModes')]
    public function searchFindsValuesThatOnlyExistInTheWorkspace(string $viewMode): void
    {
        $changed = $this->add('tt_content', 'changed', ['header' => 'Old headline', 'CType' => 'text']);
        $this->add('tt_content', 'unchanged', ['header' => 'Fresh headline in live', 'CType' => 'text']);
        $this->switchWorkspace(self::WORKSPACE);
        $this->modifyRecord('tt_content', $changed, ['header' => 'Fresh headline in draft']);
        $this->add('tt_content', 'new', ['header' => 'Fresh new record', 'CType' => 'text']);

        $fresh = $this->renderList(self::STORAGE, ['table' => 'tt_content', 'displayMode' => $viewMode, 'searchTerm' => 'fresh']);
        $this->assertListedAndCounted(['changed', 'unchanged', 'new'], $fresh, 'tt_content');

        $old = $this->renderList(self::STORAGE, ['table' => 'tt_content', 'displayMode' => $viewMode, 'searchTerm' => 'old headline']);
        $this->assertListedAndCounted([], $old, 'tt_content', 'The live header of a changed record is no longer found.');
        self::assertSame('No records match the current search.', $old->emptyMessage());
    }

    #[Test]
    #[DataProvider('alternativeViewModes')]
    public function searchByLabelAndByUidGivesTheSameResultInLiveAndWorkspace(string $viewMode): void
    {
        $this->seedSearchContent();
        $uid = (string)$this->uid('tt_content', 'body');

        self::assertSame(
            ['LIVE' => ['label'], 'workspace' => ['label']],
            $this->searchInLiveAndWorkspace('tt_content', $viewMode, 'findme-header'),
        );
        self::assertSame(
            ['LIVE' => ['body'], 'workspace' => ['body']],
            $this->searchInLiveAndWorkspace('tt_content', $viewMode, $uid),
            'A numeric search term matches the uid.',
        );
    }

    #[Test]
    #[DataProvider('alternativeViewModes')]
    public function searchAcrossPageLevelsGivesTheSameResultInLiveAndWorkspace(string $viewMode): void
    {
        $this->add('tt_content', 'here', ['header' => 'Deepsearch here', 'CType' => 'text'], self::STORAGE);
        $this->add('tt_content', 'below', ['header' => 'Deepsearch below', 'CType' => 'text'], self::SUB_STORAGE);
        $this->add('tt_content', 'elsewhere', ['header' => 'Deepsearch elsewhere', 'CType' => 'text'], self::SECOND_STORAGE);

        self::assertSame(
            ['LIVE' => ['below', 'here'], 'workspace' => ['below', 'here']],
            $this->searchInLiveAndWorkspace('tt_content', $viewMode, 'deepsearch', ['search_levels' => '2']),
        );
        self::assertSame(
            ['LIVE' => ['here'], 'workspace' => ['here']],
            $this->searchInLiveAndWorkspace('tt_content', $viewMode, 'deepsearch'),
            'Without search levels only the current page is searched.',
        );
    }

    #[Test]
    #[DataProvider('fieldsCoreSearches')]
    public function searchInWorkspaceLooksAtTheSameFieldsAsInLive(string $table, string $term, string $expected): void
    {
        $this->seedSearchContent();

        self::assertSame(
            ['LIVE' => [$expected], 'workspace' => [$expected]],
            $this->searchInLiveAndWorkspace($table, 'compact', $term),
            'Search term "' . $term . '" in ' . $table . ', no workspace versions involved.',
        );
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function fieldsCoreSearches(): iterable
    {
        yield 'tt_content.bodytext' => ['tt_content', 'findme-body', 'body'];
        yield 'tt_content.subheader' => ['tt_content', 'findme-subheader', 'subheader'];
        yield 'pages.nav_title' => ['pages', 'findme-navtitle', 'nav'];
        yield 'pages.abstract' => ['pages', 'findme-abstract', 'abstract'];
    }

    #[Test]
    public function searchInWorkspaceLooksAtTheSameFieldsAsInLiveForATableWithALabelOutsideColumns(): void
    {
        $item = $this->add(self::ITEM_TABLE, 'item', ['name' => 'findme-name']);
        $this->connection(self::ITEM_TABLE)->update(self::ITEM_TABLE, ['internal_code' => 'findme-code'], ['uid' => $item]);

        self::assertSame(
            [
                'findme-name' => ['LIVE' => ['item'], 'workspace' => ['item']],
                'findme-code' => ['LIVE' => [], 'workspace' => []],
            ],
            [
                'findme-name' => $this->searchInLiveAndWorkspace(self::ITEM_TABLE, 'compact', 'findme-name'),
                'findme-code' => $this->searchInLiveAndWorkspace(self::ITEM_TABLE, 'compact', 'findme-code'),
            ],
            'LIVE defines the reference: core searches the TCA column "name" and not the label column "internal_code".',
        );
    }

    #[Test]
    public function searchInWorkspaceFindsARecordThroughItsTranslationLikeInLive(): void
    {
        $this->localizeRecord('pages', self::STORAGE, self::GERMAN);
        $uid = $this->add('tt_content', 'translated', ['header' => 'English headline', 'CType' => 'text']);
        $german = $this->localizeRecord('tt_content', $uid, self::GERMAN);
        $this->modifyRecord('tt_content', $german, ['header' => 'Findme-deutsch']);

        self::assertSame(
            ['LIVE' => ['translated'], 'workspace' => ['translated']],
            $this->searchInLiveAndWorkspace('tt_content', 'compact', 'findme-deutsch', ['languages' => ['0', '1']]),
        );
    }

    #[Test]
    #[DataProvider('alternativeViewModes')]
    public function searchInWorkspaceEvaluatesTranslationsChangedInsideTheWorkspace(string $viewMode): void
    {
        $this->localizeRecord('pages', self::STORAGE, self::GERMAN);

        $toMatch = $this->add('tt_content', 'trans-to-match', ['header' => 'Plain parent one', 'CType' => 'text']);
        $toMatchDe = $this->localizeRecord('tt_content', $toMatch, self::GERMAN);
        $this->modifyRecord('tt_content', $toMatchDe, ['header' => 'Plain german one']);

        $toMiss = $this->add('tt_content', 'trans-to-miss', ['header' => 'Plain parent two', 'CType' => 'text']);
        $toMissDe = $this->localizeRecord('tt_content', $toMiss, self::GERMAN);
        $this->modifyRecord('tt_content', $toMissDe, ['header' => 'Draftterm live german']);

        $parentVersionedMatch = $this->add('tt_content', 'parent-versioned-match', ['header' => 'Plain parent three', 'CType' => 'text']);
        $parentVersionedMatchDe = $this->localizeRecord('tt_content', $parentVersionedMatch, self::GERMAN);
        $this->modifyRecord('tt_content', $parentVersionedMatchDe, ['header' => 'Plain german three']);

        $parentVersionedMiss = $this->add('tt_content', 'parent-versioned-miss', ['header' => 'Plain parent four', 'CType' => 'text']);
        $parentVersionedMissDe = $this->localizeRecord('tt_content', $parentVersionedMiss, self::GERMAN);
        $this->modifyRecord('tt_content', $parentVersionedMissDe, ['header' => 'Draftterm live four']);

        $this->switchWorkspace(self::WORKSPACE);
        $this->modifyRecord('tt_content', $toMatchDe, ['header' => 'Draftterm changed in ws']);
        $this->modifyRecord('tt_content', $toMissDe, ['header' => 'Term removed in ws']);
        $this->modifyRecord('tt_content', $parentVersionedMatch, ['header' => 'Parent edited in ws']);
        $this->modifyRecord('tt_content', $parentVersionedMatchDe, ['header' => 'Draftterm changed with edited parent']);
        $this->modifyRecord('tt_content', $parentVersionedMiss, ['header' => 'Parent edited four']);
        $this->modifyRecord('tt_content', $parentVersionedMissDe, ['header' => 'Term removed with edited parent']);

        $list = $this->renderList(self::STORAGE, [
            'table' => 'tt_content',
            'displayMode' => $viewMode,
            'searchTerm' => 'draftterm',
            'languages' => ['0', '1'],
        ]);

        $this->assertListedAndCounted(['parent-versioned-match', 'trans-to-match'], $list, 'tt_content');
    }

    #[Test]
    #[DataProvider('alternativeViewModes')]
    public function numericSearchInWorkspaceMatchesShownUidAndNotPhysicalVersionUid(string $viewMode): void
    {
        $liveUid = $this->add('tt_content', 'edited', ['header' => 'Live record', 'CType' => 'text']);
        $this->switchWorkspace(self::WORKSPACE);
        $this->modifyRecord('tt_content', $liveUid, ['header' => 'Workspace edited record']);

        $versionRow = $this->rawRows('tt_content', 't3ver_wsid = ' . self::WORKSPACE . ' AND t3ver_oid = ' . $liveUid)[0] ?? [];
        $versionUid = is_numeric($versionRow['uid'] ?? null) ? (int)$versionRow['uid'] : 0;
        self::assertGreaterThan(0, $versionUid);
        self::assertNotSame($liveUid, $versionUid);

        $byLiveUid = $this->renderList(self::STORAGE, ['table' => 'tt_content', 'displayMode' => $viewMode, 'searchTerm' => (string)$liveUid]);
        $this->assertListedAndCounted(['edited'], $byLiveUid, 'tt_content');

        $byVersionUid = $this->renderList(self::STORAGE, ['table' => 'tt_content', 'displayMode' => $viewMode, 'searchTerm' => (string)$versionUid]);
        $this->assertListedAndCounted([], $byVersionUid, 'tt_content', 'Searching by the physical version uid must not match the record.');
    }

    #[Test]
    public function searchInWorkspaceTreatsOnlyIntegersAsUidLikeInLive(): void
    {
        foreach (range(1, 10) as $number) {
            $this->add('tt_content', 'record-' . $number, ['header' => 'Record ' . $number, 'CType' => 'text']);
        }
        self::assertSame(10, $this->uid('tt_content', 'record-10'), 'Fixture check: a record with uid 10 exists.');

        self::assertSame(
            [
                '1e1' => ['LIVE' => [], 'workspace' => []],
                '10.0' => ['LIVE' => [], 'workspace' => []],
            ],
            [
                '1e1' => $this->searchInLiveAndWorkspace('tt_content', 'compact', '1e1'),
                '10.0' => $this->searchInLiveAndWorkspace('tt_content', 'compact', '10.0'),
            ],
        );
    }

    #[Test]
    #[DataProvider('alternativeViewModes')]
    public function searchAndFilterAreCombinedWithAndInTheWorkspace(string $viewMode): void
    {
        $visible = $this->add('tt_content', 'visible', ['header' => 'Combined visible', 'CType' => 'text']);
        $this->add('tt_content', 'hidden-live', ['header' => 'Combined hidden in live', 'CType' => 'text', 'hidden' => 1]);
        $this->add('tt_content', 'other', ['header' => 'Something else', 'CType' => 'text', 'hidden' => 1]);
        $this->switchWorkspace(self::WORKSPACE);
        $this->modifyRecord('tt_content', $visible, ['hidden' => 1]);

        $list = $this->renderList(self::STORAGE, self::listQuery('tt_content', $viewMode, ['hidden' => '1'], ['searchTerm' => 'combined']));

        $this->assertListedAndCounted(['visible', 'hidden-live'], $list, 'tt_content');
    }

    #[Test]
    #[DataProvider('alternativeViewModes')]
    public function multiTableSearchInWorkspaceListsOnlyTablesWithMatches(string $viewMode): void
    {
        $content = $this->add('tt_content', 'content', ['header' => 'Old', 'CType' => 'text']);
        $this->add('sys_category', 'category', ['title' => 'Unrelated category']);
        $this->switchWorkspace(self::WORKSPACE);
        $this->modifyRecord('tt_content', $content, ['header' => 'Overviewterm in draft']);

        $list = $this->renderList(self::STORAGE, ['displayMode' => $viewMode, 'searchTerm' => 'overviewterm']);

        $this->assertListedAndCounted(['content'], $list, 'tt_content');
        self::assertFalse($list->hasTable('sys_category'), 'A table without a match is not rendered.');
    }

    // ------------------------------------------------------------------
    // Fixtures and helpers
    // ------------------------------------------------------------------

    private function seedSearchContent(): void
    {
        $this->add('tt_content', 'label', ['header' => 'Findme-header', 'CType' => 'text']);
        $this->add('tt_content', 'body', ['header' => 'Body carrier', 'CType' => 'text', 'bodytext' => 'A text with findme-body inside.']);
        $this->add('tt_content', 'subheader', ['header' => 'Subheader carrier', 'CType' => 'text', 'subheader' => 'Findme-subheader']);
        $this->add('pages', 'nav', ['title' => 'Navigation carrier', 'nav_title' => 'Findme-navtitle', 'doktype' => 1, 'hidden' => 0]);
        $this->add('pages', 'abstract', ['title' => 'Abstract carrier', 'abstract' => 'Findme-abstract', 'doktype' => 1, 'hidden' => 0]);
    }

    /**
     * Runs the same search on the storage page in LIVE and in workspace 1.
     *
     * @param array<string, mixed> $additional
     * @return array{LIVE: list<string>, workspace: list<string>}
     */
    private function searchInLiveAndWorkspace(string $table, string $viewMode, string $term, array $additional = []): array
    {
        $query = ['table' => $table, 'displayMode' => $viewMode, 'searchTerm' => $term] + $additional;

        $this->switchWorkspace(self::LIVE);
        $live = $this->listed($this->renderList(self::STORAGE, $query), $table);
        $this->switchWorkspace(self::WORKSPACE);
        $workspace = $this->listed($this->renderList(self::STORAGE, $query), $table);
        $this->switchWorkspace(self::LIVE);

        return ['LIVE' => $live, 'workspace' => $workspace];
    }
}
