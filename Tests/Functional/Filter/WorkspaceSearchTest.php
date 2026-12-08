<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Tests\Functional\Filter;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Webconsulting\RecordsListTypes\Controller\RecordListController;
use Webconsulting\RecordsListTypes\RecordList\AlternativeDatabaseRecordList;

/**
 * Search box inside a workspace for alternative views: overlaid values, field
 * parity with LIVE, numeric UID matching, translations, recursive levels,
 * filter combination, and multi-table overview.
 */
#[CoversClass(AlternativeDatabaseRecordList::class)]
#[CoversClass(RecordListController::class)]
final class WorkspaceSearchTest extends AbstractRecordFilterTestCase
{
    #[Test]
    public function workspaceSearchFindsDraftAndNewValuesMatchesLiveFieldsAndIgnoresOldLiveValues(): void
    {
        $changed = $this->add('tt_content', 'changed', ['header' => 'Old headline', 'CType' => 'text']);
        $this->add('tt_content', 'unchanged', ['header' => 'Fresh headline in live', 'CType' => 'text']);
        $this->add('tt_content', 'body', ['header' => 'Body carrier', 'CType' => 'text', 'bodytext' => 'A text with findme-body inside.']);
        $this->add('tt_content', 'subheader', ['header' => 'Subheader carrier', 'CType' => 'text', 'subheader' => 'Findme-subheader']);
        $this->add('pages', 'nav', ['title' => 'Navigation carrier', 'nav_title' => 'Findme-navtitle', 'doktype' => 1, 'hidden' => 0]);
        $this->add('pages', 'abstract', ['title' => 'Abstract carrier', 'abstract' => 'Findme-abstract', 'doktype' => 1, 'hidden' => 0]);
        $item = $this->add(self::ITEM_TABLE, 'item', ['name' => 'findme-name']);
        $this->connection(self::ITEM_TABLE)->update(self::ITEM_TABLE, ['internal_code' => 'findme-code'], ['uid' => $item]);

        // Field search parity between LIVE and workspace (before modifying records).
        foreach ([
            ['tt_content', 'findme-body', 'body'],
            ['tt_content', 'findme-subheader', 'subheader'],
            ['pages', 'findme-navtitle', 'nav'],
            ['pages', 'findme-abstract', 'abstract'],
            [self::ITEM_TABLE, 'findme-name', 'item'],
        ] as [$table, $term, $expected]) {
            self::assertSame(
                ['LIVE' => [$expected], 'workspace' => [$expected]],
                $this->searchInLiveAndWorkspace($table, 'compact', $term),
                $table . ' / ' . $term,
            );
        }
        // Non-column label field is not searched in LIVE or workspace.
        self::assertSame(
            ['LIVE' => [], 'workspace' => []],
            $this->searchInLiveAndWorkspace(self::ITEM_TABLE, 'compact', 'findme-code'),
        );

        // Workspace draft & new records match across alternative views; stale live header no longer matches.
        $this->switchWorkspace(self::WORKSPACE);
        $this->modifyRecord('tt_content', $changed, ['header' => 'Fresh headline in draft']);
        $this->add('tt_content', 'new', ['header' => 'Fresh new record', 'CType' => 'text']);

        foreach (['grid', 'compact', 'teaser'] as $viewMode) {
            $fresh = $this->renderList(self::STORAGE, ['table' => 'tt_content', 'displayMode' => $viewMode, 'searchTerm' => 'fresh']);
            $this->assertListedAndCounted(['changed', 'unchanged', 'new'], $fresh, 'tt_content', $viewMode);

            $old = $this->renderList(self::STORAGE, ['table' => 'tt_content', 'displayMode' => $viewMode, 'searchTerm' => 'old headline']);
            $this->assertListedAndCounted([], $old, 'tt_content', $viewMode);
            self::assertSame('No records match the current search.', $old->emptyMessage());
        }
    }

    #[Test]
    public function numericSearchMatchesShownUidOnlyAndRejectsPhysicalVersionUidAndNonIntegers(): void
    {
        $liveUid = $this->add('tt_content', 'edited', ['header' => 'Live record', 'CType' => 'text']);
        foreach (range(2, 10) as $number) {
            $this->add('tt_content', 'record-' . $number, ['header' => 'Filler ' . chr(95 + $number), 'CType' => 'text']);
        }
        $this->switchWorkspace(self::WORKSPACE);
        $this->modifyRecord('tt_content', $liveUid, ['header' => 'Workspace edited record']);

        $versionRow = $this->rawRows('tt_content', 't3ver_wsid = ' . self::WORKSPACE . ' AND t3ver_oid = ' . $liveUid)[0] ?? [];
        $versionUid = is_numeric($versionRow['uid'] ?? null) ? (int)$versionRow['uid'] : 0;
        self::assertGreaterThan(0, $versionUid);
        self::assertNotSame($liveUid, $versionUid);

        $byLiveUid = $this->renderList(self::STORAGE, ['table' => 'tt_content', 'displayMode' => 'compact', 'searchTerm' => (string)$liveUid]);
        $this->assertListedAndCounted(['edited'], $byLiveUid, 'tt_content');

        $byVersionUid = $this->renderList(self::STORAGE, ['table' => 'tt_content', 'displayMode' => 'compact', 'searchTerm' => (string)$versionUid]);
        $this->assertListedAndCounted([], $byVersionUid, 'tt_content', 'Physical version uid must not match.');

        foreach (['1e1', '10.0'] as $nonInteger) {
            self::assertSame(
                ['LIVE' => [], 'workspace' => []],
                $this->searchInLiveAndWorkspace('tt_content', 'compact', $nonInteger),
            );
        }
    }

    #[Test]
    public function workspaceSearchCoversPageLevelsAndWorkspaceChangedTranslations(): void
    {
        $this->add('tt_content', 'here', ['header' => 'Deepsearch here', 'CType' => 'text'], self::STORAGE);
        $this->add('tt_content', 'below', ['header' => 'Deepsearch below', 'CType' => 'text'], self::SUB_STORAGE);
        $this->add('tt_content', 'elsewhere', ['header' => 'Deepsearch elsewhere', 'CType' => 'text'], self::SECOND_STORAGE);

        self::assertSame(
            ['LIVE' => ['below', 'here'], 'workspace' => ['below', 'here']],
            $this->searchInLiveAndWorkspace('tt_content', 'compact', 'deepsearch', ['search_levels' => '2']),
        );
        self::assertSame(
            ['LIVE' => ['here'], 'workspace' => ['here']],
            $this->searchInLiveAndWorkspace('tt_content', 'compact', 'deepsearch'),
        );

        // Connected translations: live parity + workspace-edited translations (with unversioned and versioned parents).
        $this->localizeRecord('pages', self::STORAGE, self::GERMAN);
        $toMatch = $this->add('tt_content', 'trans-to-match', ['header' => 'Plain parent one', 'CType' => 'text']);
        $toMatchDe = $this->localizeRecord('tt_content', $toMatch, self::GERMAN);
        $this->modifyRecord('tt_content', $toMatchDe, ['header' => 'Findme-live-deutsch']);

        $toMiss = $this->add('tt_content', 'trans-to-miss', ['header' => 'Plain parent two', 'CType' => 'text']);
        $toMissDe = $this->localizeRecord('tt_content', $toMiss, self::GERMAN);
        $this->modifyRecord('tt_content', $toMissDe, ['header' => 'Draftterm live german']);

        $parentVersioned = $this->add('tt_content', 'parent-versioned-match', ['header' => 'Plain parent three', 'CType' => 'text']);
        $parentVersionedDe = $this->localizeRecord('tt_content', $parentVersioned, self::GERMAN);
        $this->modifyRecord('tt_content', $parentVersionedDe, ['header' => 'Plain german three']);

        self::assertSame(
            ['LIVE' => ['trans-to-match'], 'workspace' => ['trans-to-match']],
            $this->searchInLiveAndWorkspace('tt_content', 'compact', 'findme-live-deutsch', ['languages' => ['0', '1']]),
        );

        $this->switchWorkspace(self::WORKSPACE);
        $this->modifyRecord('tt_content', $toMatchDe, ['header' => 'Draftterm changed in ws']);
        $this->modifyRecord('tt_content', $toMissDe, ['header' => 'Term removed in ws']);
        $this->modifyRecord('tt_content', $parentVersioned, ['header' => 'Parent edited in ws']);
        $this->modifyRecord('tt_content', $parentVersionedDe, ['header' => 'Draftterm changed with edited parent']);

        $list = $this->renderList(self::STORAGE, [
            'table' => 'tt_content',
            'displayMode' => 'compact',
            'searchTerm' => 'draftterm',
            'languages' => ['0', '1'],
        ]);
        $this->assertListedAndCounted(['parent-versioned-match', 'trans-to-match'], $list, 'tt_content');
    }

    #[Test]
    public function workspaceSearchCombinesWithFiltersAndHidesNonMatchingTablesInOverview(): void
    {
        $visible = $this->add('tt_content', 'visible', ['header' => 'Combined visible', 'CType' => 'text']);
        $this->add('tt_content', 'hidden-live', ['header' => 'Combined hidden in live', 'CType' => 'text', 'hidden' => 1]);
        $this->add('tt_content', 'other', ['header' => 'Something else', 'CType' => 'text', 'hidden' => 1]);
        $this->add('sys_category', 'category', ['title' => 'Unrelated category']);

        $this->switchWorkspace(self::WORKSPACE);
        $this->modifyRecord('tt_content', $visible, ['header' => 'Combined draft', 'hidden' => 1]);

        $combined = $this->renderList(self::STORAGE, self::listQuery('tt_content', 'compact', ['hidden' => '1'], ['searchTerm' => 'combined']));
        $this->assertListedAndCounted(['visible', 'hidden-live'], $combined, 'tt_content');

        $overview = $this->renderList(self::STORAGE, ['displayMode' => 'compact', 'searchTerm' => 'combined draft']);
        $this->assertListedAndCounted(['visible'], $overview, 'tt_content');
        self::assertFalse($overview->hasTable('sys_category'));
    }

    /**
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
