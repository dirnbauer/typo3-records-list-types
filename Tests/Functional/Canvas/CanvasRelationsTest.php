<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Tests\Functional\Canvas;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Schema\TcaSchemaFactory;
use Webconsulting\RecordsListTypes\Service\ViewTypeRegistry;
use Webconsulting\RecordsListTypes\Tests\Functional\Filter\AbstractRecordFilterTestCase;

/**
 * Functional tests for Canvas relation data in LIVE and real workspaces
 * created via DataHandler.
 */
final class CanvasRelationsTest extends AbstractRecordFilterTestCase
{
    private const string CANVAS_FIXTURE_TSCONFIG = <<<'TS'
mod.web_list.viewMode.allowed := addToList(canvas)
mod.web_list.viewMode.types.canvas.templateRootPath = EXT:test_canvas_fixture/Resources/Private/Templates/
TS;

    private const string CANVAS_ITEM_TABLE = 'tx_testcanvasfixture_item';
    private const string CANVAS_TAG_TABLE = 'tx_testcanvasfixture_tag';

    protected array $testExtensionsToLoad = [
        'webconsulting/records-list-types',
        __DIR__ . '/../Filter/Fixtures/Extensions/test_filter_fixture',
        __DIR__ . '/../Fixtures/Extensions/test_canvas_fixture',
    ];

    protected function setPageTsConfig(int $pageId, string $tsConfig): void
    {
        parent::setPageTsConfig($pageId, $tsConfig);
        $this->get(ViewTypeRegistry::class)->clearCache();
    }

    #[Test]
    public function liveRelationsCoverCategoriesDirectRelationsParentAndOneWayMm(): void
    {
        $this->setPageTsConfig(self::SECOND_STORAGE, self::CANVAS_FIXTURE_TSCONFIG);

        $parentCat = $this->add('sys_category', 'sports', ['title' => 'Sports'], self::SECOND_STORAGE);
        $childCat = $this->add('sys_category', 'local', ['title' => 'Local', 'parent' => $parentCat], self::SECOND_STORAGE);

        $targetContent = $this->add('tt_content', 'target', [
            'header' => 'Target Element',
            'CType' => 'text',
            'categories' => (string)$parentCat,
        ], self::SECOND_STORAGE);
        $sourceContent = $this->add('tt_content', 'source', [
            'header' => 'Source Element',
            'CType' => 'shortcut',
            'records' => 'tt_content_' . $targetContent,
            'categories' => $parentCat . ',' . $childCat,
        ], self::SECOND_STORAGE);

        $feGroup = $this->add('fe_groups', 'members', ['title' => 'Members'], self::SECOND_STORAGE);
        $feUser = $this->add('fe_users', 'alice', [
            'username' => 'alice',
            'usergroup' => (string)$feGroup,
        ], self::SECOND_STORAGE);

        $tag = $this->add(self::CANVAS_TAG_TABLE, 'featured', ['title' => 'Featured'], self::SECOND_STORAGE);
        $item = $this->add(self::CANVAS_ITEM_TABLE, 'article', [
            'title' => 'Article',
            'tags' => (string)$tag,
        ], self::SECOND_STORAGE);

        $payload = $this->renderCanvasPayload(self::SECOND_STORAGE);
        $links = $this->extractLinks($payload);
        $records = $this->recordsByCardIdAcrossZones($payload);

        // Categories turned around: content -> category
        self::assertContains(['tt_content:' . $targetContent, 'sys_category:' . $parentCat, 'Categories'], $links);
        self::assertContains(['tt_content:' . $sourceContent, 'sys_category:' . $parentCat, 'Categories'], $links);
        self::assertContains(['tt_content:' . $sourceContent, 'sys_category:' . $childCat, 'Categories'], $links);
        // Direct group relation stored in tt_content.records
        self::assertContains(['tt_content:' . $sourceContent, 'tt_content:' . $targetContent, 'Items'], $links);
        // Direct select relation stored in fe_users.usergroup
        self::assertContains(['fe_users:' . $feUser, 'fe_groups:' . $feGroup, 'Groups'], $links);
        // Intra-table parent relation keeps stored direction child -> parent
        self::assertContains(['sys_category:' . $childCat, 'sys_category:' . $parentCat, 'Parent'], $links);
        // One-way MM relation without MM_opposite_field keeps stored direction item -> tag
        self::assertContains([self::CANVAS_ITEM_TABLE . ':' . $item, self::CANVAS_TAG_TABLE . ':' . $tag, 'Tags'], $links);
        self::assertCount(7, $links);

        // Check relationCount and related text alternatives on both ends
        // (sys_category sorts by title -> Local before Sports; tt_content sorts by sorting -> newest on top).
        $sourceCard = $records['tt_content:' . $sourceContent];
        self::assertSame(3, $sourceCard['relationCount']);
        self::assertSame([
            ['label' => 'Categories', 'titles' => ['Local', 'Sports']],
            ['label' => 'Items', 'titles' => ['Target Element']],
        ], $sourceCard['related']);

        $sportsCard = $records['sys_category:' . $parentCat];
        self::assertSame(3, $sportsCard['relationCount']);
        self::assertSame([
            ['label' => 'Used by Page Content', 'titles' => ['Source Element', 'Target Element']],
            ['label' => 'Used by Category', 'titles' => ['Local']],
        ], $sportsCard['related']);

        $tagCard = $records[self::CANVAS_TAG_TABLE . ':' . $tag];
        self::assertSame(1, $tagCard['relationCount']);
        self::assertSame([
            ['label' => 'Used by Canvas fixture item', 'titles' => ['Article']],
        ], $tagCard['related']);
    }

    #[Test]
    public function relationsOffCanvasSoftReferencesAndTranslationPointersAreOmitted(): void
    {
        $this->setPageTsConfig(
            self::SECOND_STORAGE,
            self::CANVAS_FIXTURE_TSCONFIG . "\nmod.web_list.viewMode.types.canvas.itemsLimitPerTable = 2",
        );
        $this->localizeRecord('pages', self::SECOND_STORAGE, self::GERMAN);

        // Target on another page (not on canvas)
        $offPageCat = $this->add('sys_category', 'offPage', ['title' => 'Off-Page Category'], self::STORAGE);

        // Subpage on SECOND_STORAGE for testing soft reference via header_link
        $subPage = $this->add('pages', 'sub', ['title' => 'Subpage', 'doktype' => 1], self::SECOND_STORAGE);

        // DataHandler inserts new tt_content elements at the top, so creating `truncated`
        // first leaves it at position 3 (beyond itemsLimitPerTable = 2).
        $truncated = $this->add('tt_content', 'third', [
            'header' => 'Third Truncated',
            'CType' => 'text',
        ], self::SECOND_STORAGE);
        $second = $this->add('tt_content', 'second', [
            'header' => 'Second',
            'CType' => 'text',
        ], self::SECOND_STORAGE);
        $first = $this->add('tt_content', 'first', [
            'header' => 'First',
            'CType' => 'shortcut',
            'categories' => (string)$offPageCat,
            'header_link' => 't3://page?uid=' . $subPage,
            'records' => 'tt_content_' . $truncated,
        ], self::SECOND_STORAGE);

        // Localize second -> creates l10n_parent and l10n_source rows in sys_refindex
        $this->localizeRecord('tt_content', $second, self::GERMAN);

        $payload = $this->renderCanvasPayload(self::SECOND_STORAGE, ['languages' => ['0', '1']]);
        $links = $this->extractLinks($payload);
        $records = $this->recordsByCardIdAcrossZones($payload);

        self::assertArrayHasKey('tt_content:' . $first, $records);
        self::assertArrayHasKey('tt_content:' . $second, $records);
        self::assertArrayNotHasKey('tt_content:' . $truncated, $records);
        self::assertArrayHasKey('pages:' . $subPage, $records);
        self::assertSame([], $links);
        self::assertSame(0, $records['tt_content:' . $first]['relationCount']);
        self::assertSame(0, $records['tt_content:' . $second]['relationCount']);
    }

    #[Test]
    public function connectedTranslationRelationsAreReportedForParentCard(): void
    {
        $this->setPageTsConfig(self::SECOND_STORAGE, self::CANVAS_FIXTURE_TSCONFIG);
        $this->localizeRecord('pages', self::SECOND_STORAGE, self::GERMAN);

        $sharedCat = $this->add('sys_category', 'shared', ['title' => 'Alpha Shared'], self::SECOND_STORAGE);
        $germanOnlyCat = $this->add('sys_category', 'germanOnly', ['title' => 'Beta German Only'], self::SECOND_STORAGE);

        $parent = $this->add('tt_content', 'parent', [
            'header' => 'English Parent',
            'CType' => 'text',
            'categories' => (string)$sharedCat,
        ], self::SECOND_STORAGE);
        $translation = $this->localizeRecord('tt_content', $parent, self::GERMAN);
        // Translation keeps sharedCat (must deduplicate) and adds germanOnlyCat
        $this->modifyRecord('tt_content', $translation, [
            'header' => 'German Translation',
            'categories' => $sharedCat . ',' . $germanOnlyCat,
        ]);
        // Another content element points directly to the German translation record
        $referrer = $this->add('tt_content', 'referrer', [
            'header' => 'Referrer',
            'CType' => 'shortcut',
            'records' => 'tt_content_' . $translation,
        ], self::SECOND_STORAGE);

        $payload = $this->renderCanvasPayload(self::SECOND_STORAGE, ['languages' => ['0', '1']]);
        $links = $this->extractLinks($payload);
        $records = $this->recordsByCardIdAcrossZones($payload);

        self::assertContains(['tt_content:' . $parent, 'sys_category:' . $sharedCat, 'Categories'], $links);
        self::assertContains(['tt_content:' . $parent, 'sys_category:' . $germanOnlyCat, 'Categories'], $links);
        self::assertContains(['tt_content:' . $referrer, 'tt_content:' . $parent, 'Items'], $links);
        self::assertCount(3, $links);

        $parentCard = $records['tt_content:' . $parent];
        self::assertSame(3, $parentCard['relationCount']);
        self::assertSame([
            ['label' => 'Categories', 'titles' => ['Beta German Only', 'Alpha Shared']],
            ['label' => 'Used by Page Content', 'titles' => ['Referrer']],
        ], $parentCard['related']);

        // In a workspace, removing germanOnlyCat on the German translation disconnects it from the parent card.
        $this->switchWorkspace(self::WORKSPACE);
        $this->modifyRecord('tt_content', $translation, ['categories' => (string)$sharedCat]);
        $wsLinks = $this->extractLinks($this->renderCanvasPayload(self::SECOND_STORAGE, ['languages' => ['0', '1']]));
        self::assertContains(['tt_content:' . $parent, 'sys_category:' . $sharedCat, 'Categories'], $wsLinks);
        self::assertNotContains(['tt_content:' . $parent, 'sys_category:' . $germanOnlyCat, 'Categories'], $wsLinks);
        self::assertContains(['tt_content:' . $referrer, 'tt_content:' . $parent, 'Items'], $wsLinks);

        // LIVE still reports the live translation's category.
        $this->switchWorkspace(self::LIVE);
        $liveLinks = $this->extractLinks($this->renderCanvasPayload(self::SECOND_STORAGE, ['languages' => ['0', '1']]));
        self::assertContains(['tt_content:' . $parent, 'sys_category:' . $germanOnlyCat, 'Categories'], $liveLinks);
    }

    #[Test]
    public function workspaceCategoryChangesAreReflectedWithoutLeakingIntoLiveOrOtherWorkspaces(): void
    {
        $this->setPageTsConfig(self::SECOND_STORAGE, self::CANVAS_FIXTURE_TSCONFIG);

        $catShared = $this->add('sys_category', 'shared', ['title' => 'Shared Category'], self::SECOND_STORAGE);
        $catAdded = $this->add('sys_category', 'added', ['title' => 'Added Category'], self::SECOND_STORAGE);

        // Two content records share catShared in LIVE so removing catShared from one
        // reproduces the core sys_refindex bug where the removed assignment lingers.
        $keep = $this->add('tt_content', 'keep', [
            'header' => 'Keep Category',
            'CType' => 'text',
            'categories' => (string)$catShared,
        ], self::SECOND_STORAGE);
        $removed = $this->add('tt_content', 'removed', [
            'header' => 'Removed Category',
            'CType' => 'text',
            'categories' => (string)$catShared,
        ], self::SECOND_STORAGE);
        $added = $this->add('tt_content', 'added', [
            'header' => 'Added Category',
            'CType' => 'text',
        ], self::SECOND_STORAGE);
        $otherWsOnly = $this->add('tt_content', 'otherWs', [
            'header' => 'Other Workspace',
            'CType' => 'text',
        ], self::SECOND_STORAGE);

        $this->switchWorkspace(self::WORKSPACE);
        $this->modifyRecord('tt_content', $removed, ['categories' => '']);
        $this->modifyRecord('tt_content', $added, ['categories' => (string)$catAdded]);

        $this->switchWorkspace(self::OTHER_WORKSPACE);
        $this->modifyRecord('tt_content', $otherWsOnly, ['categories' => (string)$catAdded]);

        // In WORKSPACE: removed is NOT connected, keep & added ARE connected, otherWsOnly is NOT.
        $this->switchWorkspace(self::WORKSPACE);
        $wsLinks = $this->extractLinks($this->renderCanvasPayload(self::SECOND_STORAGE));
        self::assertContains(['tt_content:' . $keep, 'sys_category:' . $catShared, 'Categories'], $wsLinks);
        self::assertContains(['tt_content:' . $added, 'sys_category:' . $catAdded, 'Categories'], $wsLinks);
        self::assertCount(2, $wsLinks);

        // In LIVE: live relations are untouched.
        $this->switchWorkspace(self::LIVE);
        $liveLinks = $this->extractLinks($this->renderCanvasPayload(self::SECOND_STORAGE));
        self::assertContains(['tt_content:' . $keep, 'sys_category:' . $catShared, 'Categories'], $liveLinks);
        self::assertContains(['tt_content:' . $removed, 'sys_category:' . $catShared, 'Categories'], $liveLinks);
        self::assertCount(2, $liveLinks);
    }

    #[Test]
    public function workspaceNewMovedDeletedAndModifiedRecordsReportWorkspaceRelationsWhileLiveStaysIntact(): void
    {
        $this->setPageTsConfig(self::SECOND_STORAGE, self::CANVAS_FIXTURE_TSCONFIG);

        $cat = $this->add('sys_category', 'cat', ['title' => 'Workspace Cat'], self::SECOND_STORAGE);
        $tag = $this->add(self::CANVAS_TAG_TABLE, 'tag', ['title' => 'Workspace Tag'], self::SECOND_STORAGE);
        $tagAdded = $this->add(self::CANVAS_TAG_TABLE, 'tagAdded', ['title' => 'Workspace Tag Added'], self::SECOND_STORAGE);
        $target = $this->add('tt_content', 'target', [
            'header' => 'Target',
            'CType' => 'text',
        ], self::SECOND_STORAGE);

        $changedOnlyHeader = $this->add('tt_content', 'changedHeader', [
            'header' => 'Live Header',
            'CType' => 'shortcut',
            'records' => 'tt_content_' . $target,
            'categories' => (string)$cat,
        ], self::SECOND_STORAGE);
        $clearedDirect = $this->add('tt_content', 'clearedDirect', [
            'header' => 'Cleared Direct',
            'CType' => 'shortcut',
            'records' => 'tt_content_' . $target,
        ], self::SECOND_STORAGE);
        $deletedInWs = $this->add('tt_content', 'deletedInWs', [
            'header' => 'Deleted In WS',
            'CType' => 'shortcut',
            'records' => 'tt_content_' . $target,
            'categories' => (string)$cat,
        ], self::SECOND_STORAGE);
        $deletedAfterRemoval = $this->add('tt_content', 'deletedAfterRemoval', [
            'header' => 'Deleted After Removal',
            'CType' => 'text',
            'categories' => (string)$cat,
        ], self::SECOND_STORAGE);
        $movedIn = $this->add('tt_content', 'movedIn', [
            'header' => 'Moved In',
            'CType' => 'shortcut',
            'records' => 'tt_content_' . $target,
            'categories' => (string)$cat,
        ], self::STORAGE);
        $itemChangedOnlyTitle = $this->add(self::CANVAS_ITEM_TABLE, 'itemChangedTitle', [
            'title' => 'Live Item Title',
            'tags' => (string)$tag,
            'categories' => (string)$cat,
        ], self::SECOND_STORAGE);
        $itemSwappedTag = $this->add(self::CANVAS_ITEM_TABLE, 'itemSwappedTag', [
            'title' => 'Swapped Tag Item',
            'tags' => (string)$tag,
        ], self::SECOND_STORAGE);

        $this->switchWorkspace(self::WORKSPACE);

        // Change header/title only without touching relations (also modify target & tag to verify target matching with versions)
        $this->modifyRecord('tt_content', $target, ['header' => 'Target Changed In WS']);
        $this->modifyRecord(self::CANVAS_TAG_TABLE, $tag, ['title' => 'Workspace Tag Renamed']);
        $this->modifyRecord('tt_content', $changedOnlyHeader, ['header' => 'Changed Header']);
        $this->modifyRecord(self::CANVAS_ITEM_TABLE, $itemChangedOnlyTitle, ['title' => 'Changed Item Title']);
        // Swap one-way MM tag in workspace
        $this->modifyRecord(self::CANVAS_ITEM_TABLE, $itemSwappedTag, ['tags' => (string)$tagAdded]);
        // Clear a direct field relation in the workspace
        $this->modifyRecord('tt_content', $clearedDirect, ['records' => '']);
        // Delete record directly in workspace (remains a delete-placeholder card on the canvas)
        $this->deleteRecord('tt_content', $deletedInWs);
        // Remove category in workspace, then delete the record in workspace
        $this->modifyRecord('tt_content', $deletedAfterRemoval, ['categories' => '']);
        $this->deleteRecord('tt_content', $deletedAfterRemoval);
        // Move record onto SECOND_STORAGE in workspace
        $this->moveRecord('tt_content', $movedIn, self::SECOND_STORAGE);
        // Create new category and new content element in workspace
        $wsNewCat = $this->add('sys_category', 'wsNewCat', ['title' => 'WS New Category'], self::SECOND_STORAGE);
        $wsNewContent = $this->add('tt_content', 'wsNewContent', [
            'header' => 'WS New Content',
            'CType' => 'shortcut',
            'records' => 'tt_content_' . $target,
            'categories' => $cat . ',' . $wsNewCat,
        ], self::SECOND_STORAGE);

        $wsPayload = $this->renderCanvasPayload(self::SECOND_STORAGE);
        $wsLinks = $this->extractLinks($wsPayload);
        $wsRecords = $this->recordsByCardIdAcrossZones($wsPayload);

        // Changed header/title only: all relations preserved
        self::assertContains(['tt_content:' . $changedOnlyHeader, 'sys_category:' . $cat, 'Categories'], $wsLinks);
        self::assertContains(['tt_content:' . $changedOnlyHeader, 'tt_content:' . $target, 'Items'], $wsLinks);
        self::assertContains([self::CANVAS_ITEM_TABLE . ':' . $itemChangedOnlyTitle, self::CANVAS_TAG_TABLE . ':' . $tag, 'Tags'], $wsLinks);
        self::assertContains([self::CANVAS_ITEM_TABLE . ':' . $itemChangedOnlyTitle, 'sys_category:' . $cat, 'Categories'], $wsLinks);

        // One-way MM swapped in workspace: old tag gone, new tag present
        self::assertNotContains([self::CANVAS_ITEM_TABLE . ':' . $itemSwappedTag, self::CANVAS_TAG_TABLE . ':' . $tag, 'Tags'], $wsLinks);
        self::assertContains([self::CANVAS_ITEM_TABLE . ':' . $itemSwappedTag, self::CANVAS_TAG_TABLE . ':' . $tagAdded, 'Tags'], $wsLinks);

        // Cleared direct relation: no longer connected in workspace
        self::assertNotContains(['tt_content:' . $clearedDirect, 'tt_content:' . $target, 'Items'], $wsLinks);

        // Moved record: uses stable live cardId and keeps both category and direct relations
        self::assertSame('move', $wsRecords['tt_content:' . $movedIn]['workspaceState']);
        self::assertContains(['tt_content:' . $movedIn, 'sys_category:' . $cat, 'Categories'], $wsLinks);
        self::assertContains(['tt_content:' . $movedIn, 'tt_content:' . $target, 'Items'], $wsLinks);

        // New workspace record & new workspace category: connected
        self::assertSame('new', $wsRecords['tt_content:' . $wsNewContent]['workspaceState']);
        self::assertContains(['tt_content:' . $wsNewContent, 'sys_category:' . $cat, 'Categories'], $wsLinks);
        self::assertContains(['tt_content:' . $wsNewContent, 'sys_category:' . $wsNewCat, 'Categories'], $wsLinks);
        self::assertContains(['tt_content:' . $wsNewContent, 'tt_content:' . $target, 'Items'], $wsLinks);

        // Deleted in workspace: delete-placeholder cards reflect their workspace row's relations
        self::assertSame('deleted', $wsRecords['tt_content:' . $deletedInWs]['workspaceState']);
        self::assertContains(['tt_content:' . $deletedInWs, 'sys_category:' . $cat, 'Categories'], $wsLinks);
        self::assertContains(['tt_content:' . $deletedInWs, 'tt_content:' . $target, 'Items'], $wsLinks);
        self::assertSame('deleted', $wsRecords['tt_content:' . $deletedAfterRemoval]['workspaceState']);
        self::assertNotContains(['tt_content:' . $deletedAfterRemoval, 'sys_category:' . $cat, 'Categories'], $wsLinks);

        // Switch back to LIVE: live relations are intact and workspace records do not exist
        $this->switchWorkspace(self::LIVE);
        $livePayload = $this->renderCanvasPayload(self::SECOND_STORAGE);
        $liveLinks = $this->extractLinks($livePayload);
        $liveRecords = $this->recordsByCardIdAcrossZones($livePayload);

        self::assertArrayNotHasKey('tt_content:' . $movedIn, $liveRecords);
        self::assertArrayNotHasKey('tt_content:' . $wsNewContent, $liveRecords);
        self::assertArrayNotHasKey('sys_category:' . $wsNewCat, $liveRecords);
        self::assertContains(['tt_content:' . $clearedDirect, 'tt_content:' . $target, 'Items'], $liveLinks);
        self::assertContains(['tt_content:' . $changedOnlyHeader, 'sys_category:' . $cat, 'Categories'], $liveLinks);
        self::assertContains(['tt_content:' . $deletedInWs, 'sys_category:' . $cat, 'Categories'], $liveLinks);
        self::assertContains(['tt_content:' . $deletedAfterRemoval, 'sys_category:' . $cat, 'Categories'], $liveLinks);
        self::assertContains([self::CANVAS_ITEM_TABLE . ':' . $itemSwappedTag, self::CANVAS_TAG_TABLE . ':' . $tag, 'Tags'], $liveLinks);
        self::assertNotContains([self::CANVAS_ITEM_TABLE . ':' . $itemSwappedTag, self::CANVAS_TAG_TABLE . ':' . $tagAdded, 'Tags'], $liveLinks);
    }

    #[Test]
    public function excludeFieldRelationsAreHiddenFromRestrictedEditorsInLiveAndWorkspaceAndShownToAdmins(): void
    {
        $this->setPageTsConfig(self::SECOND_STORAGE, self::CANVAS_FIXTURE_TSCONFIG);

        $cat = $this->add('sys_category', 'cat', ['title' => 'Restricted Cat'], self::SECOND_STORAGE);
        $subPage = $this->add('pages', 'sub', [
            'title' => 'Referenced Page',
            'doktype' => 1,
            'perms_userid' => 1,
            'perms_groupid' => 1,
            'perms_user' => 31,
            'perms_group' => 31,
            'perms_everybody' => 0,
        ], self::SECOND_STORAGE);
        $target = $this->add('tt_content', 'target', [
            'header' => 'Public Target',
            'CType' => 'text',
        ], self::SECOND_STORAGE);
        // `records` is NOT exclude; `categories` and `pages` ARE exclude fields on tt_content.
        $source = $this->add('tt_content', 'source', [
            'header' => 'Source',
            'CType' => 'shortcut',
            'records' => 'tt_content_' . $target,
            'pages' => (string)$subPage,
            'categories' => (string)$cat,
        ], self::SECOND_STORAGE);

        // Admin sees all three relations in LIVE and WORKSPACE.
        $adminLiveLinks = $this->extractLinks($this->renderCanvasPayload(self::SECOND_STORAGE));
        self::assertContains(['tt_content:' . $source, 'tt_content:' . $target, 'Items'], $adminLiveLinks);
        self::assertContains(['tt_content:' . $source, 'sys_category:' . $cat, 'Categories'], $adminLiveLinks);
        self::assertContains(['tt_content:' . $source, 'pages:' . $subPage, 'Startingpoint'], $adminLiveLinks);

        // Restricted editor (no non_exclude_fields): sees only `records`, neither `categories` nor `pages`.
        $editor = $this->logIn(self::EDITOR);
        self::assertFalse($editor->check('non_exclude_fields', 'tt_content:categories'));
        self::assertFalse($editor->check('non_exclude_fields', 'tt_content:pages'));

        $editorLiveLinks = $this->extractLinks($this->renderCanvasPayload(self::SECOND_STORAGE));
        self::assertSame([
            ['tt_content:' . $source, 'tt_content:' . $target, 'Items'],
        ], $editorLiveLinks);

        // Same check in workspace (where turned-around MM uses the direct MM table path).
        $this->switchWorkspace(self::WORKSPACE);
        $editorWsLinks = $this->extractLinks($this->renderCanvasPayload(self::SECOND_STORAGE));
        self::assertSame([
            ['tt_content:' . $source, 'tt_content:' . $target, 'Items'],
        ], $editorWsLinks);

        // Granting non_exclude_fields exposes both relations immediately.
        $editor->groupData['non_exclude_fields'] = 'tt_content:categories,tt_content:pages';
        $permittedWsLinks = $this->extractLinks($this->renderCanvasPayload(self::SECOND_STORAGE));
        self::assertContains(['tt_content:' . $source, 'tt_content:' . $target, 'Items'], $permittedWsLinks);
        self::assertContains(['tt_content:' . $source, 'sys_category:' . $cat, 'Categories'], $permittedWsLinks);
        self::assertContains(['tt_content:' . $source, 'pages:' . $subPage, 'Startingpoint'], $permittedWsLinks);
    }

    #[Test]
    public function relatedCardTitlesDoNotLeakExcludedTitleFieldValues(): void
    {
        $this->setPageTsConfig(self::SECOND_STORAGE, self::CANVAS_FIXTURE_TSCONFIG);

        $groupUid = $this->add('fe_groups', 'secretGroup', ['title' => 'Editors Group'], self::SECOND_STORAGE);
        $userUid = $this->add('fe_users', 'secretUser', [
            'username' => 'public_handle',
            'name' => 'Secret Full Name',
            'usergroup' => (string)$groupUid,
        ], self::SECOND_STORAGE);

        $editor = $this->logIn(self::EDITOR);
        $editor->groupData['tables_select'] = 'pages,fe_users,fe_groups';
        $editor->groupData['non_exclude_fields'] = '';

        $restrictedRecords = $this->recordsByCardIdAcrossZones($this->renderCanvasPayload(self::SECOND_STORAGE));
        $restrictedUserCard = $restrictedRecords['fe_users:' . $userUid];
        $restrictedGroupCard = $restrictedRecords['fe_groups:' . $groupUid];

        self::assertSame('public_handle', $restrictedUserCard['title']);
        self::assertSame([
            ['label' => 'Used by Website User', 'titles' => ['public_handle']],
        ], $restrictedGroupCard['related']);

        $editor->groupData['non_exclude_fields'] = 'fe_users:name';
        $grantedRecords = $this->recordsByCardIdAcrossZones($this->renderCanvasPayload(self::SECOND_STORAGE));
        self::assertSame('Secret Full Name', $grantedRecords['fe_users:' . $userUid]['title']);
        self::assertSame([
            ['label' => 'Used by Website User', 'titles' => ['Secret Full Name']],
        ], $grantedRecords['fe_groups:' . $groupUid]['related']);
    }

    #[Test]
    public function staleReferenceIndexRowsAreDroppedFromCanvasRelations(): void
    {
        $this->setPageTsConfig(self::SECOND_STORAGE, self::CANVAS_FIXTURE_TSCONFIG);

        $cat = $this->add('sys_category', 'staleCat', ['title' => 'Legacy Category'], self::SECOND_STORAGE);
        $source = $this->add('tt_content', 'staleSource', ['header' => 'Source', 'CType' => 'text'], self::SECOND_STORAGE);
        $target = $this->add('tt_content', 'staleTarget', ['header' => 'Target', 'CType' => 'text'], self::SECOND_STORAGE);

        // Insert stale sys_refindex rows simulating fields removed from TCA without a refindex update.
        $refIndexConnection = $this->connection('sys_refindex');
        $refIndexConnection->insert('sys_refindex', [
            'hash' => md5('stale-direct-' . $source . '-' . $target),
            'tablename' => 'tt_content',
            'recuid' => $source,
            'field' => 'removed_secret_relation',
            'hidden' => 0,
            'starttime' => 0,
            'endtime' => 2147483647,
            't3ver_state' => 0,
            'flexpointer' => '',
            'softref_key' => '',
            'softref_id' => '',
            'sorting' => 0,
            'workspace' => 0,
            'ref_table' => 'tt_content',
            'ref_uid' => $target,
            'ref_field' => '',
            'ref_hidden' => 0,
            'ref_starttime' => 0,
            'ref_endtime' => 2147483647,
            'ref_t3ver_state' => 0,
            'ref_sorting' => 0,
            'ref_string' => '',
        ]);
        $refIndexConnection->insert('sys_refindex', [
            'hash' => md5('stale-opposite-' . $cat . '-' . $source),
            'tablename' => 'sys_category',
            'recuid' => $cat,
            'field' => 'items',
            'hidden' => 0,
            'starttime' => 0,
            'endtime' => 2147483647,
            't3ver_state' => 0,
            'flexpointer' => '',
            'softref_key' => '',
            'softref_id' => '',
            'sorting' => 0,
            'workspace' => 0,
            'ref_table' => 'tt_content',
            'ref_uid' => $source,
            'ref_field' => 'removed_categories',
            'ref_hidden' => 0,
            'ref_starttime' => 0,
            'ref_endtime' => 2147483647,
            'ref_t3ver_state' => 0,
            'ref_sorting' => 0,
            'ref_string' => '',
        ]);

        // Restricted editor must not receive either stale edge.
        $editor = $this->logIn(self::EDITOR);
        $editor->groupData['tables_select'] = 'tt_content,sys_category';
        $editor->groupData['non_exclude_fields'] = '';
        self::assertSame([], $this->extractLinks($this->renderCanvasPayload(self::SECOND_STORAGE)));

        // Admin must not receive either stale edge either.
        $this->logIn(self::ADMIN);
        self::assertSame([], $this->extractLinks($this->renderCanvasPayload(self::SECOND_STORAGE)));
    }

    #[Test]
    public function workspaceOffCanvasOverrideSwitchesOffLiveRelationForUnversionedRecord(): void
    {
        $this->setPageTsConfig(self::SECOND_STORAGE, self::CANVAS_FIXTURE_TSCONFIG);

        $onCanvasTarget = $this->add('tt_content', 'onCanvasTarget', [
            'header' => 'On Canvas Target',
            'CType' => 'text',
        ], self::SECOND_STORAGE);
        $offCanvasTarget = $this->add('tt_content', 'offCanvasTarget', [
            'header' => 'Off Canvas Target',
            'CType' => 'text',
        ], self::STORAGE);
        $unversionedSource = $this->add('tt_content', 'source', [
            'header' => 'Unversioned Source',
            'CType' => 'shortcut',
            'records' => 'tt_content_' . $onCanvasTarget,
        ], self::SECOND_STORAGE);

        // Simulate a workspace sys_refindex row for the unversioned live record pointing
        // only to an off-canvas target (e.g. a relation resolved differently in the workspace).
        $this->connection('sys_refindex')->insert('sys_refindex', [
            'hash' => md5('ws-offcanvas-override-' . $unversionedSource . '-' . $offCanvasTarget),
            'tablename' => 'tt_content',
            'recuid' => $unversionedSource,
            'field' => 'records',
            'hidden' => 0,
            'starttime' => 0,
            'endtime' => 2147483647,
            't3ver_state' => 0,
            'flexpointer' => '',
            'softref_key' => '',
            'softref_id' => '',
            'sorting' => 0,
            'workspace' => self::WORKSPACE,
            'ref_table' => 'tt_content',
            'ref_uid' => $offCanvasTarget,
            'ref_field' => '',
            'ref_hidden' => 0,
            'ref_starttime' => 0,
            'ref_endtime' => 2147483647,
            'ref_t3ver_state' => 0,
            'ref_sorting' => 0,
            'ref_string' => '',
        ]);

        // In LIVE, the on-canvas relation is present.
        self::assertSame([
            ['tt_content:' . $unversionedSource, 'tt_content:' . $onCanvasTarget, 'Items'],
        ], $this->extractLinks($this->renderCanvasPayload(self::SECOND_STORAGE)));

        // In WORKSPACE, the off-canvas workspace row switches off the live row even though
        // the target-filtered relation query never fetches the off-canvas row itself.
        $this->switchWorkspace(self::WORKSPACE);
        self::assertSame([], $this->extractLinks($this->renderCanvasPayload(self::SECOND_STORAGE)));
        $this->switchWorkspace(self::LIVE);
    }

    #[Test]
    public function workspaceMmReaderIgnoresOppositeFieldPointingToRemovedOrNonMatchingLocalField(): void
    {
        $this->setPageTsConfig(self::SECOND_STORAGE, self::CANVAS_FIXTURE_TSCONFIG);

        $cat = $this->add('sys_category', 'legacy', ['title' => 'Legacy Category'], self::SECOND_STORAGE);
        $content = $this->add('tt_content', 'article', [
            'header' => 'Article',
            'CType' => 'text',
            'categories' => (string)$cat,
        ], self::SECOND_STORAGE);

        // Sanity check: while sys_category.items exists, the edge appears in WORKSPACE.
        $this->switchWorkspace(self::WORKSPACE);
        self::assertSame([
            ['tt_content:' . $content, 'sys_category:' . $cat, 'Categories'],
        ], $this->extractLinks($this->renderCanvasPayload(self::SECOND_STORAGE)));

        $tcaSchemaFactory = $this->get(TcaSchemaFactory::class);
        $originalTca = $GLOBALS['TCA'];
        self::assertIsArray($originalTca);

        try {
            // Case 1: local field sys_category.items removed from TCA while tt_content.categories
            // still declares MM_opposite_field = items and old sys_category_record_mm rows remain.
            $removedLocalFieldTca = $originalTca;
            unset($removedLocalFieldTca['sys_category']['columns']['items']);
            $GLOBALS['TCA'] = $removedLocalFieldTca;
            $tcaSchemaFactory->rebuild($removedLocalFieldTca);

            $this->switchWorkspace(self::LIVE);
            self::assertSame([], $this->extractLinks($this->renderCanvasPayload(self::SECOND_STORAGE)));

            $this->switchWorkspace(self::WORKSPACE);
            self::assertSame(
                [],
                $this->extractLinks($this->renderCanvasPayload(self::SECOND_STORAGE)),
                'Workspace MM reader must not emit an edge when the local MM_opposite_field no longer exists.',
            );

            // Case 2: local field sys_category.items repurposed to a non-MM column.
            $repurposedLocalFieldTca = $originalTca;
            $repurposedLocalFieldTca['sys_category']['columns']['items'] = [
                'label' => 'Repurposed items',
                'config' => ['type' => 'input'],
            ];
            $GLOBALS['TCA'] = $repurposedLocalFieldTca;
            $tcaSchemaFactory->rebuild($repurposedLocalFieldTca);

            self::assertSame(
                [],
                $this->extractLinks($this->renderCanvasPayload(self::SECOND_STORAGE)),
                'Workspace MM reader must not emit an edge when the local field no longer uses the same MM table.',
            );
        } finally {
            $GLOBALS['TCA'] = $originalTca;
            $tcaSchemaFactory->rebuild($originalTca);
            $this->switchWorkspace(self::LIVE);
        }
    }

    /**
     * @param array<string, mixed> $additionalQuery
     * @return array<string, mixed>
     */
    private function renderCanvasPayload(int $pageId, array $additionalQuery = []): array
    {
        $html = $this->renderList($pageId, ['displayMode' => 'canvas'] + $additionalQuery)->html;
        $document = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $node = $document->querySelector('#canvas-payload');
        self::assertNotNull($node, 'Expected #canvas-payload in rendered Canvas fixture.');
        $decoded = json_decode(trim((string)$node->textContent), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        $result = [];
        foreach ($decoded as $key => $value) {
            $result[(string)$key] = $value;
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $payload
     * @return list<array{0: string, 1: string, 2: string}>
     */
    private function extractLinks(array $payload): array
    {
        $config = $payload['config'] ?? null;
        self::assertIsArray($config);
        $rawLinks = $config['links'] ?? null;
        self::assertIsArray($rawLinks);

        $links = [];
        foreach ($rawLinks as $entry) {
            self::assertIsArray($entry);
            self::assertCount(3, $entry);
            self::assertIsString($entry[0] ?? null);
            self::assertIsString($entry[1] ?? null);
            self::assertIsString($entry[2] ?? null);
            $links[] = [$entry[0], $entry[1], $entry[2]];
        }

        return $links;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, array<string, mixed>>
     */
    private function recordsByCardIdAcrossZones(array $payload): array
    {
        $zones = $payload['zones'] ?? null;
        self::assertIsArray($zones);
        $byCardId = [];
        foreach ($zones as $zone) {
            self::assertIsArray($zone);
            $records = $zone['records'] ?? null;
            self::assertIsArray($records);
            foreach ($records as $record) {
                self::assertIsArray($record);
                $cardId = $record['cardId'] ?? null;
                self::assertIsString($cardId);
                $typed = [];
                foreach ($record as $key => $value) {
                    $typed[(string)$key] = $value;
                }
                $byCardId[$cardId] = $typed;
            }
        }

        return $byCardId;
    }
}
