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
    public function liveRelationsCoverCategoriesDirectParentOneWayMmAndOmitOffCanvasSoftRefsAndTranslations(): void
    {
        // Part 1 on SECOND_STORAGE: categories, direct group, select, parent, one-way MM + text alternatives.
        $this->setPageTsConfig(self::SECOND_STORAGE, self::CANVAS_FIXTURE_TSCONFIG);
        $parentCat = $this->add('sys_category', 'sports', ['title' => 'Sports'], self::SECOND_STORAGE);
        $childCat = $this->add('sys_category', 'local', ['title' => 'Local', 'parent' => $parentCat], self::SECOND_STORAGE);
        $targetContent = $this->add('tt_content', 'target', ['header' => 'Target Element', 'CType' => 'text', 'categories' => (string)$parentCat], self::SECOND_STORAGE);
        $sourceContent = $this->add('tt_content', 'source', [
            'header' => 'Source Element', 'CType' => 'shortcut', 'records' => 'tt_content_' . $targetContent, 'categories' => $parentCat . ',' . $childCat,
        ], self::SECOND_STORAGE);
        $feGroup = $this->add('fe_groups', 'members', ['title' => 'Members'], self::SECOND_STORAGE);
        $feUser = $this->add('fe_users', 'alice', ['username' => 'alice', 'usergroup' => (string)$feGroup], self::SECOND_STORAGE);
        $tag = $this->add(self::CANVAS_TAG_TABLE, 'featured', ['title' => 'Featured'], self::SECOND_STORAGE);
        $item = $this->add(self::CANVAS_ITEM_TABLE, 'article', ['title' => 'Article', 'tags' => (string)$tag], self::SECOND_STORAGE);

        $payload = $this->renderCanvasPayload(self::SECOND_STORAGE);
        $links = $this->extractLinks($payload);
        $records = $this->recordsByCardIdAcrossZones($payload);

        self::assertContains(['tt_content:' . $targetContent, 'sys_category:' . $parentCat, 'Categories'], $links);
        self::assertContains(['tt_content:' . $sourceContent, 'sys_category:' . $parentCat, 'Categories'], $links);
        self::assertContains(['tt_content:' . $sourceContent, 'sys_category:' . $childCat, 'Categories'], $links);
        self::assertContains(['tt_content:' . $sourceContent, 'tt_content:' . $targetContent, 'Items'], $links);
        self::assertContains(['fe_users:' . $feUser, 'fe_groups:' . $feGroup, 'Groups'], $links);
        self::assertContains(['sys_category:' . $childCat, 'sys_category:' . $parentCat, 'Parent'], $links);
        self::assertContains([self::CANVAS_ITEM_TABLE . ':' . $item, self::CANVAS_TAG_TABLE . ':' . $tag, 'Tags'], $links);
        self::assertCount(7, $links);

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
        self::assertSame([['label' => 'Used by Canvas fixture item', 'titles' => ['Article']]], $tagCard['related']);

        // Part 2 on SUB_STORAGE: off-canvas targets, truncated targets, soft references and translation pointers omitted.
        $this->setPageTsConfig(self::SUB_STORAGE, self::CANVAS_FIXTURE_TSCONFIG . "\nmod.web_list.viewMode.types.canvas.itemsLimitPerTable = 2");
        $this->localizeRecord('pages', self::SUB_STORAGE, self::GERMAN);
        $subPage = $this->add('pages', 'sub', ['title' => 'Subpage', 'doktype' => 1], self::SUB_STORAGE);
        $truncated = $this->add('tt_content', 'third', ['header' => 'Third Truncated', 'CType' => 'text'], self::SUB_STORAGE);
        $second = $this->add('tt_content', 'second', ['header' => 'Second', 'CType' => 'text'], self::SUB_STORAGE);
        $first = $this->add('tt_content', 'first', [
            'header' => 'First', 'CType' => 'shortcut', 'categories' => (string)$parentCat,
            'header_link' => 't3://page?uid=' . $subPage, 'records' => 'tt_content_' . $truncated,
        ], self::SUB_STORAGE);
        $this->localizeRecord('tt_content', $second, self::GERMAN);

        $subPayload = $this->renderCanvasPayload(self::SUB_STORAGE, ['languages' => ['0', '1']]);
        $subRecords = $this->recordsByCardIdAcrossZones($subPayload);
        self::assertArrayHasKey('tt_content:' . $first, $subRecords);
        self::assertArrayHasKey('tt_content:' . $second, $subRecords);
        self::assertArrayNotHasKey('tt_content:' . $truncated, $subRecords);
        self::assertArrayHasKey('pages:' . $subPage, $subRecords);
        self::assertSame([], $this->extractLinks($subPayload));
        self::assertSame(0, $subRecords['tt_content:' . $first]['relationCount']);
        self::assertSame(0, $subRecords['tt_content:' . $second]['relationCount']);
    }

    #[Test]
    public function connectedTranslationRelationsAreReportedForParentCard(): void
    {
        $this->setPageTsConfig(self::SECOND_STORAGE, self::CANVAS_FIXTURE_TSCONFIG);
        $this->localizeRecord('pages', self::SECOND_STORAGE, self::GERMAN);

        $sharedCat = $this->add('sys_category', 'shared', ['title' => 'Alpha Shared'], self::SECOND_STORAGE);
        $germanOnlyCat = $this->add('sys_category', 'germanOnly', ['title' => 'Beta German Only'], self::SECOND_STORAGE);
        $parent = $this->add('tt_content', 'parent', ['header' => 'English Parent', 'CType' => 'text', 'categories' => (string)$sharedCat], self::SECOND_STORAGE);
        $translation = $this->localizeRecord('tt_content', $parent, self::GERMAN);
        $this->modifyRecord('tt_content', $translation, ['header' => 'German Translation', 'categories' => $sharedCat . ',' . $germanOnlyCat]);
        $referrer = $this->add('tt_content', 'referrer', ['header' => 'Referrer', 'CType' => 'shortcut', 'records' => 'tt_content_' . $translation], self::SECOND_STORAGE);

        $payload = $this->renderCanvasPayload(self::SECOND_STORAGE, ['languages' => ['0', '1']]);
        $links = $this->extractLinks($payload);
        self::assertContains(['tt_content:' . $parent, 'sys_category:' . $sharedCat, 'Categories'], $links);
        self::assertContains(['tt_content:' . $parent, 'sys_category:' . $germanOnlyCat, 'Categories'], $links);
        self::assertContains(['tt_content:' . $referrer, 'tt_content:' . $parent, 'Items'], $links);
        self::assertCount(3, $links);

        $parentCard = $this->recordsByCardIdAcrossZones($payload)['tt_content:' . $parent];
        self::assertSame(3, $parentCard['relationCount']);
        self::assertSame([
            ['label' => 'Categories', 'titles' => ['Beta German Only', 'Alpha Shared']],
            ['label' => 'Used by Page Content', 'titles' => ['Referrer']],
        ], $parentCard['related']);

        $this->switchWorkspace(self::WORKSPACE);
        $this->modifyRecord('tt_content', $translation, ['categories' => (string)$sharedCat]);
        $wsLinks = $this->extractLinks($this->renderCanvasPayload(self::SECOND_STORAGE, ['languages' => ['0', '1']]));
        self::assertContains(['tt_content:' . $parent, 'sys_category:' . $sharedCat, 'Categories'], $wsLinks);
        self::assertNotContains(['tt_content:' . $parent, 'sys_category:' . $germanOnlyCat, 'Categories'], $wsLinks);
        self::assertContains(['tt_content:' . $referrer, 'tt_content:' . $parent, 'Items'], $wsLinks);

        $this->switchWorkspace(self::LIVE);
        self::assertContains(
            ['tt_content:' . $parent, 'sys_category:' . $germanOnlyCat, 'Categories'],
            $this->extractLinks($this->renderCanvasPayload(self::SECOND_STORAGE, ['languages' => ['0', '1']])),
        );
    }

    #[Test]
    public function workspaceRelationsReflectCategoryChangesNewMovedDeletedRecordsAndOffCanvasOverrides(): void
    {
        $this->setPageTsConfig(self::STORAGE, self::CANVAS_FIXTURE_TSCONFIG);
        $this->setPageTsConfig(self::SECOND_STORAGE, self::CANVAS_FIXTURE_TSCONFIG);
        $this->setPageTsConfig(self::SUB_STORAGE, self::CANVAS_FIXTURE_TSCONFIG);

        // 1. Category add/remove + other-workspace isolation on STORAGE.
        $catShared = $this->add('sys_category', 'shared', ['title' => 'Shared Category'], self::STORAGE);
        $catAdded = $this->add('sys_category', 'added', ['title' => 'Added Category'], self::STORAGE);
        $keep = $this->add('tt_content', 'keep', ['header' => 'Keep Category', 'CType' => 'text', 'categories' => (string)$catShared], self::STORAGE);
        $removed = $this->add('tt_content', 'removed', ['header' => 'Removed Category', 'CType' => 'text', 'categories' => (string)$catShared], self::STORAGE);
        $added = $this->add('tt_content', 'added', ['header' => 'Added Category', 'CType' => 'text'], self::STORAGE);
        $otherWsOnly = $this->add('tt_content', 'otherWs', ['header' => 'Other Workspace', 'CType' => 'text'], self::STORAGE);

        // 2. Modified/moved/deleted/new records & one-way MM swap on SECOND_STORAGE.
        $cat = $this->add('sys_category', 'cat', ['title' => 'Workspace Cat'], self::SECOND_STORAGE);
        $tag = $this->add(self::CANVAS_TAG_TABLE, 'tag', ['title' => 'Workspace Tag'], self::SECOND_STORAGE);
        $tagAdded = $this->add(self::CANVAS_TAG_TABLE, 'tagAdded', ['title' => 'Workspace Tag Added'], self::SECOND_STORAGE);
        $target = $this->add('tt_content', 'target', ['header' => 'Target', 'CType' => 'text'], self::SECOND_STORAGE);
        $changedOnlyHeader = $this->add('tt_content', 'changedHeader', ['header' => 'Live Header', 'CType' => 'shortcut', 'records' => 'tt_content_' . $target, 'categories' => (string)$cat], self::SECOND_STORAGE);
        $clearedDirect = $this->add('tt_content', 'clearedDirect', ['header' => 'Cleared Direct', 'CType' => 'shortcut', 'records' => 'tt_content_' . $target], self::SECOND_STORAGE);
        $deletedInWs = $this->add('tt_content', 'deletedInWs', ['header' => 'Deleted In WS', 'CType' => 'shortcut', 'records' => 'tt_content_' . $target, 'categories' => (string)$cat], self::SECOND_STORAGE);
        $deletedAfterRemoval = $this->add('tt_content', 'deletedAfterRemoval', ['header' => 'Deleted After Removal', 'CType' => 'text', 'categories' => (string)$cat], self::SECOND_STORAGE);
        $movedIn = $this->add('tt_content', 'movedIn', ['header' => 'Moved In', 'CType' => 'shortcut', 'records' => 'tt_content_' . $target, 'categories' => (string)$cat], self::STORAGE);
        $itemChangedOnlyTitle = $this->add(self::CANVAS_ITEM_TABLE, 'itemChangedTitle', ['title' => 'Live Item Title', 'tags' => (string)$tag, 'categories' => (string)$cat], self::SECOND_STORAGE);
        $itemSwappedTag = $this->add(self::CANVAS_ITEM_TABLE, 'itemSwappedTag', ['title' => 'Swapped Tag Item', 'tags' => (string)$tag], self::SECOND_STORAGE);

        // 3. Unversioned record with workspace off-canvas override on SUB_STORAGE.
        $onCanvasTarget = $this->add('tt_content', 'onCanvasTarget', ['header' => 'On Canvas Target', 'CType' => 'text'], self::SUB_STORAGE);
        $unversionedSource = $this->add('tt_content', 'unversionedSource', ['header' => 'Unversioned Source', 'CType' => 'shortcut', 'records' => 'tt_content_' . $onCanvasTarget], self::SUB_STORAGE);

        // Perform workspace modifications.
        $this->switchWorkspace(self::WORKSPACE);
        $this->modifyRecord('tt_content', $removed, ['categories' => '']);
        $this->modifyRecord('tt_content', $added, ['categories' => (string)$catAdded]);

        $this->modifyRecord('tt_content', $target, ['header' => 'Target Changed In WS']);
        $this->modifyRecord(self::CANVAS_TAG_TABLE, $tag, ['title' => 'Workspace Tag Renamed']);
        $this->modifyRecord('tt_content', $changedOnlyHeader, ['header' => 'Changed Header']);
        $this->modifyRecord(self::CANVAS_ITEM_TABLE, $itemChangedOnlyTitle, ['title' => 'Changed Item Title']);
        $this->modifyRecord(self::CANVAS_ITEM_TABLE, $itemSwappedTag, ['tags' => (string)$tagAdded]);
        $this->modifyRecord('tt_content', $clearedDirect, ['records' => '']);
        $this->deleteRecord('tt_content', $deletedInWs);
        $this->modifyRecord('tt_content', $deletedAfterRemoval, ['categories' => '']);
        $this->deleteRecord('tt_content', $deletedAfterRemoval);
        $this->moveRecord('tt_content', $movedIn, self::SECOND_STORAGE);
        $wsNewCat = $this->add('sys_category', 'wsNewCat', ['title' => 'WS New Category'], self::SECOND_STORAGE);
        $wsNewContent = $this->add('tt_content', 'wsNewContent', [
            'header' => 'WS New Content', 'CType' => 'shortcut', 'records' => 'tt_content_' . $target, 'categories' => $cat . ',' . $wsNewCat,
        ], self::SECOND_STORAGE);

        $this->switchWorkspace(self::OTHER_WORKSPACE);
        $this->modifyRecord('tt_content', $otherWsOnly, ['categories' => (string)$catAdded]);

        // Simulate a workspace sys_refindex row for unversionedSource pointing only to an off-canvas target.
        $this->connection('sys_refindex')->insert('sys_refindex', [
            'hash' => md5('ws-offcanvas-override-' . $unversionedSource . '-' . $keep),
            'tablename' => 'tt_content', 'recuid' => $unversionedSource, 'field' => 'records',
            'hidden' => 0, 'starttime' => 0, 'endtime' => 2147483647, 't3ver_state' => 0,
            'flexpointer' => '', 'softref_key' => '', 'softref_id' => '', 'sorting' => 0,
            'workspace' => self::WORKSPACE, 'ref_table' => 'tt_content', 'ref_uid' => $keep,
            'ref_field' => '', 'ref_hidden' => 0, 'ref_starttime' => 0, 'ref_endtime' => 2147483647, 'ref_t3ver_state' => 0, 'ref_sorting' => 0, 'ref_string' => '',
        ]);

        // Assert WORKSPACE 1 results across all three pages.
        $this->switchWorkspace(self::WORKSPACE);
        $wsStorageLinks = $this->extractLinks($this->renderCanvasPayload(self::STORAGE));
        self::assertContains(['tt_content:' . $keep, 'sys_category:' . $catShared, 'Categories'], $wsStorageLinks);
        self::assertContains(['tt_content:' . $added, 'sys_category:' . $catAdded, 'Categories'], $wsStorageLinks);
        self::assertCount(2, $wsStorageLinks);

        $wsSecondPayload = $this->renderCanvasPayload(self::SECOND_STORAGE);
        $wsSecondLinks = $this->extractLinks($wsSecondPayload);
        $wsSecondRecords = $this->recordsByCardIdAcrossZones($wsSecondPayload);
        self::assertContains(['tt_content:' . $changedOnlyHeader, 'sys_category:' . $cat, 'Categories'], $wsSecondLinks);
        self::assertContains(['tt_content:' . $changedOnlyHeader, 'tt_content:' . $target, 'Items'], $wsSecondLinks);
        self::assertContains([self::CANVAS_ITEM_TABLE . ':' . $itemChangedOnlyTitle, self::CANVAS_TAG_TABLE . ':' . $tag, 'Tags'], $wsSecondLinks);
        self::assertContains([self::CANVAS_ITEM_TABLE . ':' . $itemChangedOnlyTitle, 'sys_category:' . $cat, 'Categories'], $wsSecondLinks);
        self::assertNotContains([self::CANVAS_ITEM_TABLE . ':' . $itemSwappedTag, self::CANVAS_TAG_TABLE . ':' . $tag, 'Tags'], $wsSecondLinks);
        self::assertContains([self::CANVAS_ITEM_TABLE . ':' . $itemSwappedTag, self::CANVAS_TAG_TABLE . ':' . $tagAdded, 'Tags'], $wsSecondLinks);
        self::assertNotContains(['tt_content:' . $clearedDirect, 'tt_content:' . $target, 'Items'], $wsSecondLinks);
        self::assertSame('move', $wsSecondRecords['tt_content:' . $movedIn]['workspaceState']);
        self::assertContains(['tt_content:' . $movedIn, 'sys_category:' . $cat, 'Categories'], $wsSecondLinks);
        self::assertContains(['tt_content:' . $movedIn, 'tt_content:' . $target, 'Items'], $wsSecondLinks);
        self::assertSame('new', $wsSecondRecords['tt_content:' . $wsNewContent]['workspaceState']);
        self::assertContains(['tt_content:' . $wsNewContent, 'sys_category:' . $cat, 'Categories'], $wsSecondLinks);
        self::assertContains(['tt_content:' . $wsNewContent, 'sys_category:' . $wsNewCat, 'Categories'], $wsSecondLinks);
        self::assertContains(['tt_content:' . $wsNewContent, 'tt_content:' . $target, 'Items'], $wsSecondLinks);
        self::assertSame('deleted', $wsSecondRecords['tt_content:' . $deletedInWs]['workspaceState']);
        self::assertContains(['tt_content:' . $deletedInWs, 'sys_category:' . $cat, 'Categories'], $wsSecondLinks);
        self::assertContains(['tt_content:' . $deletedInWs, 'tt_content:' . $target, 'Items'], $wsSecondLinks);
        self::assertSame('deleted', $wsSecondRecords['tt_content:' . $deletedAfterRemoval]['workspaceState']);
        self::assertNotContains(['tt_content:' . $deletedAfterRemoval, 'sys_category:' . $cat, 'Categories'], $wsSecondLinks);

        self::assertSame([], $this->extractLinks($this->renderCanvasPayload(self::SUB_STORAGE)));

        // Assert LIVE stays untouched across all three pages.
        $this->switchWorkspace(self::LIVE);
        $liveStorageLinks = $this->extractLinks($this->renderCanvasPayload(self::STORAGE));
        self::assertContains(['tt_content:' . $keep, 'sys_category:' . $catShared, 'Categories'], $liveStorageLinks);
        self::assertContains(['tt_content:' . $removed, 'sys_category:' . $catShared, 'Categories'], $liveStorageLinks);
        self::assertCount(2, $liveStorageLinks);

        $liveSecondPayload = $this->renderCanvasPayload(self::SECOND_STORAGE);
        $liveSecondLinks = $this->extractLinks($liveSecondPayload);
        $liveSecondRecords = $this->recordsByCardIdAcrossZones($liveSecondPayload);
        self::assertArrayNotHasKey('tt_content:' . $movedIn, $liveSecondRecords);
        self::assertArrayNotHasKey('tt_content:' . $wsNewContent, $liveSecondRecords);
        self::assertArrayNotHasKey('sys_category:' . $wsNewCat, $liveSecondRecords);
        self::assertContains(['tt_content:' . $clearedDirect, 'tt_content:' . $target, 'Items'], $liveSecondLinks);
        self::assertContains(['tt_content:' . $changedOnlyHeader, 'sys_category:' . $cat, 'Categories'], $liveSecondLinks);
        self::assertContains(['tt_content:' . $deletedInWs, 'sys_category:' . $cat, 'Categories'], $liveSecondLinks);
        self::assertContains(['tt_content:' . $deletedAfterRemoval, 'sys_category:' . $cat, 'Categories'], $liveSecondLinks);
        self::assertContains([self::CANVAS_ITEM_TABLE . ':' . $itemSwappedTag, self::CANVAS_TAG_TABLE . ':' . $tag, 'Tags'], $liveSecondLinks);
        self::assertNotContains([self::CANVAS_ITEM_TABLE . ':' . $itemSwappedTag, self::CANVAS_TAG_TABLE . ':' . $tagAdded, 'Tags'], $liveSecondLinks);

        self::assertSame(
            [['tt_content:' . $unversionedSource, 'tt_content:' . $onCanvasTarget, 'Items']],
            $this->extractLinks($this->renderCanvasPayload(self::SUB_STORAGE)),
        );
    }

    #[Test]
    public function excludeFieldRelationsAndRelatedCardTitlesRespectEditorPermissions(): void
    {
        $this->setPageTsConfig(self::SECOND_STORAGE, self::CANVAS_FIXTURE_TSCONFIG);
        $this->setPageTsConfig(self::SUB_STORAGE, self::CANVAS_FIXTURE_TSCONFIG);

        // 1. Relation fields on SECOND_STORAGE: records is non-exclude; categories and pages are exclude.
        $cat = $this->add('sys_category', 'cat', ['title' => 'Restricted Cat'], self::SECOND_STORAGE);
        $subPage = $this->add('pages', 'sub', [
            'title' => 'Referenced Page', 'doktype' => 1, 'perms_userid' => 1, 'perms_groupid' => 1, 'perms_user' => 31, 'perms_group' => 31, 'perms_everybody' => 0,
        ], self::SECOND_STORAGE);
        $target = $this->add('tt_content', 'target', ['header' => 'Public Target', 'CType' => 'text'], self::SECOND_STORAGE);
        $source = $this->add('tt_content', 'source', [
            'header' => 'Source', 'CType' => 'shortcut', 'records' => 'tt_content_' . $target, 'pages' => (string)$subPage, 'categories' => (string)$cat,
        ], self::SECOND_STORAGE);

        // 2. Excluded title field on SUB_STORAGE: fe_users.name is exclude, username is ctrl.label.
        $groupUid = $this->add('fe_groups', 'secretGroup', ['title' => 'Editors Group'], self::SUB_STORAGE);
        $userUid = $this->add('fe_users', 'secretUser', ['username' => 'public_handle', 'name' => 'Secret Full Name', 'usergroup' => (string)$groupUid], self::SUB_STORAGE);

        // Admin sees all three relations.
        $adminLiveLinks = $this->extractLinks($this->renderCanvasPayload(self::SECOND_STORAGE));
        self::assertContains(['tt_content:' . $source, 'tt_content:' . $target, 'Items'], $adminLiveLinks);
        self::assertContains(['tt_content:' . $source, 'sys_category:' . $cat, 'Categories'], $adminLiveLinks);
        self::assertContains(['tt_content:' . $source, 'pages:' . $subPage, 'Startingpoint'], $adminLiveLinks);

        // Restricted editor: sees only non-exclude `records` (in LIVE & WORKSPACE), and `public_handle` instead of `name`.
        $editor = $this->logIn(self::EDITOR);
        $editor->groupData['tables_select'] = 'pages,tt_content,sys_category,fe_users,fe_groups';
        $editor->groupData['non_exclude_fields'] = '';

        self::assertSame([['tt_content:' . $source, 'tt_content:' . $target, 'Items']], $this->extractLinks($this->renderCanvasPayload(self::SECOND_STORAGE)));
        $restrictedSub = $this->recordsByCardIdAcrossZones($this->renderCanvasPayload(self::SUB_STORAGE));
        self::assertSame('public_handle', $restrictedSub['fe_users:' . $userUid]['title']);
        self::assertSame([['label' => 'Used by Website User', 'titles' => ['public_handle']]], $restrictedSub['fe_groups:' . $groupUid]['related']);

        $this->switchWorkspace(self::WORKSPACE);
        self::assertSame([['tt_content:' . $source, 'tt_content:' . $target, 'Items']], $this->extractLinks($this->renderCanvasPayload(self::SECOND_STORAGE)));

        // Granting exclude fields immediately exposes both relations and the full user name.
        $editor->groupData['non_exclude_fields'] = 'tt_content:categories,tt_content:pages,fe_users:name';
        $permittedWsLinks = $this->extractLinks($this->renderCanvasPayload(self::SECOND_STORAGE));
        self::assertContains(['tt_content:' . $source, 'tt_content:' . $target, 'Items'], $permittedWsLinks);
        self::assertContains(['tt_content:' . $source, 'sys_category:' . $cat, 'Categories'], $permittedWsLinks);
        self::assertContains(['tt_content:' . $source, 'pages:' . $subPage, 'Startingpoint'], $permittedWsLinks);

        $this->switchWorkspace(self::LIVE);
        $grantedSub = $this->recordsByCardIdAcrossZones($this->renderCanvasPayload(self::SUB_STORAGE));
        self::assertSame('Secret Full Name', $grantedSub['fe_users:' . $userUid]['title']);
        self::assertSame([['label' => 'Used by Website User', 'titles' => ['Secret Full Name']]], $grantedSub['fe_groups:' . $groupUid]['related']);
    }

    #[Test]
    public function staleReferenceIndexRowsAreDroppedFromCanvasRelations(): void
    {
        $this->setPageTsConfig(self::SECOND_STORAGE, self::CANVAS_FIXTURE_TSCONFIG);
        $cat = $this->add('sys_category', 'staleCat', ['title' => 'Legacy Category'], self::SECOND_STORAGE);
        $source = $this->add('tt_content', 'staleSource', ['header' => 'Source', 'CType' => 'text'], self::SECOND_STORAGE);
        $target = $this->add('tt_content', 'staleTarget', ['header' => 'Target', 'CType' => 'text'], self::SECOND_STORAGE);

        $refIndexConnection = $this->connection('sys_refindex');
        $refIndexConnection->insert('sys_refindex', [
            'hash' => md5('stale-direct-' . $source . '-' . $target),
            'tablename' => 'tt_content', 'recuid' => $source, 'field' => 'removed_secret_relation',
            'hidden' => 0, 'starttime' => 0, 'endtime' => 2147483647, 't3ver_state' => 0,
            'flexpointer' => '', 'softref_key' => '', 'softref_id' => '', 'sorting' => 0,
            'workspace' => 0, 'ref_table' => 'tt_content', 'ref_uid' => $target,
            'ref_field' => '', 'ref_hidden' => 0, 'ref_starttime' => 0, 'ref_endtime' => 2147483647, 'ref_t3ver_state' => 0, 'ref_sorting' => 0, 'ref_string' => '',
        ]);
        $refIndexConnection->insert('sys_refindex', [
            'hash' => md5('stale-opposite-' . $cat . '-' . $source),
            'tablename' => 'sys_category', 'recuid' => $cat, 'field' => 'items',
            'hidden' => 0, 'starttime' => 0, 'endtime' => 2147483647, 't3ver_state' => 0,
            'flexpointer' => '', 'softref_key' => '', 'softref_id' => '', 'sorting' => 0,
            'workspace' => 0, 'ref_table' => 'tt_content', 'ref_uid' => $source,
            'ref_field' => 'removed_categories', 'ref_hidden' => 0, 'ref_starttime' => 0, 'ref_endtime' => 2147483647, 'ref_t3ver_state' => 0, 'ref_sorting' => 0, 'ref_string' => '',
        ]);

        $editor = $this->logIn(self::EDITOR);
        $editor->groupData['tables_select'] = 'tt_content,sys_category';
        $editor->groupData['non_exclude_fields'] = '';
        self::assertSame([], $this->extractLinks($this->renderCanvasPayload(self::SECOND_STORAGE)));

        $this->logIn(self::ADMIN);
        self::assertSame([], $this->extractLinks($this->renderCanvasPayload(self::SECOND_STORAGE)));
    }

    #[Test]
    public function workspaceMmReaderIgnoresOppositeFieldPointingToRemovedOrNonMatchingLocalField(): void
    {
        $this->setPageTsConfig(self::SECOND_STORAGE, self::CANVAS_FIXTURE_TSCONFIG);
        $cat = $this->add('sys_category', 'legacy', ['title' => 'Legacy Category'], self::SECOND_STORAGE);
        $content = $this->add('tt_content', 'article', ['header' => 'Article', 'CType' => 'text', 'categories' => (string)$cat], self::SECOND_STORAGE);

        $this->switchWorkspace(self::WORKSPACE);
        self::assertSame([['tt_content:' . $content, 'sys_category:' . $cat, 'Categories']], $this->extractLinks($this->renderCanvasPayload(self::SECOND_STORAGE)));

        $tcaSchemaFactory = $this->get(TcaSchemaFactory::class);
        $originalTca = $GLOBALS['TCA'];
        self::assertIsArray($originalTca);

        try {
            $removedLocalFieldTca = $originalTca;
            unset($removedLocalFieldTca['sys_category']['columns']['items']);
            $GLOBALS['TCA'] = $removedLocalFieldTca;
            $tcaSchemaFactory->rebuild($removedLocalFieldTca);

            $this->switchWorkspace(self::LIVE);
            self::assertSame([], $this->extractLinks($this->renderCanvasPayload(self::SECOND_STORAGE)));
            $this->switchWorkspace(self::WORKSPACE);
            self::assertSame([], $this->extractLinks($this->renderCanvasPayload(self::SECOND_STORAGE)));

            $repurposedLocalFieldTca = $originalTca;
            $repurposedLocalFieldTca['sys_category']['columns']['items'] = ['label' => 'Repurposed items', 'config' => ['type' => 'input']];
            $GLOBALS['TCA'] = $repurposedLocalFieldTca;
            $tcaSchemaFactory->rebuild($repurposedLocalFieldTca);

            self::assertSame([], $this->extractLinks($this->renderCanvasPayload(self::SECOND_STORAGE)));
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
        $node = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('#canvas-payload');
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
