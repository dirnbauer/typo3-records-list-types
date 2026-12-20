<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Tests\Functional\Controller;

use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\DependencyInjection\Container;
use TYPO3\CMS\Backend\Context\PageContext;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\EventDispatcher\ListenerProvider;
use TYPO3\CMS\Core\Pagination\PaginatorInterface;
use TYPO3\CMS\Core\Pagination\SlidingWindowPagination;
use TYPO3\CMS\Core\Schema\TcaSchemaFactory;
use Webconsulting\RecordsListTypes\Controller\RecordListController;
use Webconsulting\RecordsListTypes\Event\ModifyRecordViewVariablesEvent;
use Webconsulting\RecordsListTypes\Service\ListSortingViewFactory;
use Webconsulting\RecordsListTypes\Service\RecordDisplayColumnResolver;
use Webconsulting\RecordsListTypes\Service\RecordFilterConfigurationService;
use Webconsulting\RecordsListTypes\Service\RecordGridDataProvider;
use Webconsulting\RecordsListTypes\Service\RecordViewEnrichmentContext;
use Webconsulting\RecordsListTypes\Service\RecordViewEnrichmentService;
use Webconsulting\RecordsListTypes\Service\ViewTypeRegistry;
use Webconsulting\RecordsListTypes\Tests\Functional\Filter\AbstractRecordFilterTestCase;

/**
 * Functional tests ensuring alternative views (Grid, Compact, Teaser) never
 * expose values of exclude fields, passthrough fields, diffsource, composite
 * secrets, or raw passwords the backend user may not read.
 */
final class RecordFieldPermissionTest extends AbstractRecordFilterTestCase
{
    #[Test]
    public function excludeFieldsPasswordsTitlesDisplayColumnsAndSortingRespectPermissionsAcrossViews(): void
    {
        $this->setPageTsConfig(self::STORAGE, "mod.web_list.table.tt_content.showFields = header,subheader,bodytext\n");
        $hash = '$argon2i$v=19$m=65536,t=16,p=1$c2VjcmV0c2FsdA$secretpasswordhashvalue';

        $this->add('pages', 'pageA', [
            'title' => 'Alpha Page', 'abstract' => 'Zebra Confidential Abstract', 'description' => 'Confidential Page Description',
            'doktype' => 1, 'perms_everybody' => 31,
        ], self::STORAGE);
        $this->add('pages', 'pageB', [
            'title' => 'Beta Page', 'abstract' => 'Aardvark Secret', 'doktype' => 1, 'perms_everybody' => 31,
        ], self::STORAGE);
        $this->add('tt_content', 'item', [
            'header' => 'Public Heading', 'subheader' => 'Secret Subheader Value', 'bodytext' => 'Public Bodytext Value', 'CType' => 'text',
        ], self::STORAGE);
        $this->add('tt_content', 'altLabelItem', [
            'header' => '', 'bodytext' => 'Fallback Bodytext Title', 'CType' => 'text',
        ], self::STORAGE);
        $this->add('fe_users', 'alice', [
            'username' => 'alice_login', 'name' => 'Alice Secret Realname', 'email' => 'alice.secret@example.test', 'password' => $hash,
        ], self::STORAGE);

        // Core label_alt fallback when primary label is empty.
        $altRendered = $this->renderList(self::STORAGE, ['table' => 'tt_content', 'displayMode' => 'grid']);
        self::assertStringContainsString('data-record-title="Fallback Bodytext Title"', $altRendered->html);

        $editor = $this->logIn(self::EDITOR);
        $editor->groupData['tables_select'] = 'pages,tt_content,fe_users';
        $editor->groupData['non_exclude_fields'] = '';
        $editor->pushModuleData('list/displayFields', [
            'tt_content' => ['header', 'subheader', 'bodytext'],
            'fe_users' => ['username', 'password'],
        ]);

        // 1. Teaser hides unreadable pages.abstract/description and shows them when granted.
        $teaserRestricted = $this->renderList(self::STORAGE, ['table' => 'pages', 'displayMode' => 'teaser']);
        self::assertStringContainsString('Alpha Page', $teaserRestricted->html);
        self::assertStringNotContainsString('Zebra Confidential Abstract', $teaserRestricted->html);
        self::assertStringNotContainsString('Confidential Page Description', $teaserRestricted->html);

        // 2. Grid and Compact hide exclude fields from showFields and user displayFields.
        foreach (['grid', 'compact'] as $viewMode) {
            $restricted = $this->renderList(self::STORAGE, ['table' => 'tt_content', 'displayMode' => $viewMode]);
            self::assertStringContainsString('Public Heading', $restricted->html);
            self::assertStringContainsString('Public Bodytext Value', $restricted->html);
            self::assertStringNotContainsString('Secret Subheader Value', $restricted->html);
        }

        // 3. Configured exclude titleField (fe_users.name) falls back to TCA ctrl.label (username); password hash masked.
        foreach (['grid', 'teaser', 'compact'] as $mode) {
            $feRestricted = $this->renderList(self::STORAGE, ['table' => 'fe_users', 'displayMode' => $mode]);
            self::assertStringContainsString('alice_login', $feRestricted->html);
            self::assertStringNotContainsString('Alice Secret Realname', $feRestricted->html);
            self::assertStringNotContainsString('alice.secret@example.test', $feRestricted->html);
            self::assertStringNotContainsString($hash, $feRestricted->html);
            self::assertStringNotContainsString('secretpasswordhashvalue', $feRestricted->html);
        }

        // 4. Teaser & datetime display column candidates pick first readable field.
        $resolver = $this->get(RecordDisplayColumnResolver::class);
        self::assertSame(['title', 'crdate'], array_column($resolver->getSpecificDisplayColumns('pages', ['label', 'datetime', 'teaser']), 'field'));
        self::assertSame(['header', 'crdate', 'bodytext'], array_column($resolver->getSpecificDisplayColumns('tt_content', ['label', 'datetime', 'teaser']), 'field'));

        // 5. Sortable fields and crafted sort URLs exclude unreadable exclude fields and password fields.
        $dataProvider = $this->get(RecordGridDataProvider::class);
        $pageSortable = array_column($dataProvider->getSortableFields('pages'), 'field');
        self::assertNotContains('abstract', $pageSortable);
        self::assertNotContains('description', $pageSortable);
        self::assertNotContains('password', array_column($dataProvider->getSortableFields('fe_users'), 'field'));

        $defaultOrder = $this->renderList(self::STORAGE, ['table' => 'pages', 'displayMode' => 'grid'])->uids('pages');
        $craftedOrder = $this->renderList(self::STORAGE, [
            'table' => 'pages', 'displayMode' => 'grid', 'sortingMode' => ['pages' => 'field'], 'sort' => ['pages' => ['field' => 'abstract', 'direction' => 'asc']],
        ])->uids('pages');
        self::assertSame($defaultOrder, $craftedOrder);

        // 6. Granting exclude fields restores visibility immediately.
        $editor->groupData['non_exclude_fields'] = 'pages:description';
        self::assertSame(['title', 'crdate', 'description'], array_column($resolver->getSpecificDisplayColumns('pages', ['label', 'datetime', 'teaser']), 'field'));

        $editor->groupData['non_exclude_fields'] = 'pages:abstract,tt_content:subheader,fe_users:name';
        self::assertStringContainsString('Zebra Confidential Abstract', $this->renderList(self::STORAGE, ['table' => 'pages', 'displayMode' => 'teaser'])->html);
        foreach (['grid', 'compact'] as $viewMode) {
            self::assertStringContainsString('Secret Subheader Value', $this->renderList(self::STORAGE, ['table' => 'tt_content', 'displayMode' => $viewMode])->html);
        }
        self::assertStringContainsString('Alice Secret Realname', $this->renderList(self::STORAGE, ['table' => 'fe_users', 'displayMode' => 'grid'])->html);
    }

    #[Test]
    public function passthroughFieldsRespectEditorBoundariesWhileKeepingCrdateAndTstampUsable(): void
    {
        // 1. crdate/tstamp declared as passthrough remain sortable and shown in Teaser for both admin and editor.
        $alpha = $this->add(self::PLAIN_TABLE, 'alpha', ['title' => 'Alpha']);
        $beta = $this->add(self::PLAIN_TABLE, 'beta', ['title' => 'Beta']);
        $gamma = $this->add(self::PLAIN_TABLE, 'gamma', ['title' => 'Gamma']);
        $plainConn = $this->get(ConnectionPool::class)->getConnectionForTable(self::PLAIN_TABLE);
        $plainConn->update(self::PLAIN_TABLE, ['crdate' => 3000], ['uid' => $alpha]);
        $plainConn->update(self::PLAIN_TABLE, ['crdate' => 1000], ['uid' => $beta]);
        $plainConn->update(self::PLAIN_TABLE, ['crdate' => 2000], ['uid' => $gamma]);

        $originalTca = $GLOBALS['TCA'];
        foreach (['crdate', 'tstamp'] as $field) {
            $GLOBALS['TCA'][self::PLAIN_TABLE]['columns'][$field] = ['label' => $field, 'config' => ['type' => 'passthrough']];
        }
        $this->get(TcaSchemaFactory::class)->rebuild($GLOBALS['TCA']);

        try {
            foreach ([self::ADMIN, self::EDITOR] as $userUid) {
                $this->logIn($userUid);
                self::assertContains('crdate', array_column($this->get(RecordGridDataProvider::class)->getSortableFields(self::PLAIN_TABLE), 'field'));
                self::assertContains('crdate', array_column($this->get(RecordDisplayColumnResolver::class)->getTeaserDisplayColumns(self::PLAIN_TABLE), 'field'));
                $sorted = $this->renderList(self::STORAGE, [
                    'displayMode' => 'compact', 'table' => self::PLAIN_TABLE,
                    'sortingMode' => [self::PLAIN_TABLE => 'field'], 'sort' => [self::PLAIN_TABLE => ['field' => 'crdate', 'direction' => 'asc']],
                ]);
                self::assertSame([$beta, $gamma, $alpha], $sorted->uids(self::PLAIN_TABLE));
            }
        } finally {
            $GLOBALS['TCA'] = $originalTca;
            $this->get(TcaSchemaFactory::class)->rebuild($originalTca);
        }

        // 2. Arbitrary passthrough field (l10n_source) is hidden from editors but readable by admins.
        $this->logIn(self::ADMIN);
        $this->setPageTsConfig(self::STORAGE, "mod.web_list.gridView.table.tt_content {\n titleField = l10n_source\n descriptionField = l10n_source\n}");
        $uid = $this->add('tt_content', 'record', ['header' => 'Shown title', 'CType' => 'text']);
        $this->get(ConnectionPool::class)->getConnectionForTable('tt_content')->update('tt_content', ['l10n_source' => 471100], ['uid' => $uid]);
        $query = ['table' => 'tt_content', 'displayMode' => 'grid'];

        $editor = $this->logIn(self::EDITOR);
        $editor->groupData['tables_select'] = 'pages,tt_content';
        $restricted = $this->renderList(self::STORAGE, $query);
        self::assertStringContainsString('Shown title', $restricted->html);
        self::assertStringNotContainsString('471100', $restricted->html);
        self::assertFalse($this->get(RecordFilterConfigurationService::class)->canUserReadField('tt_content', 'l10n_source'));

        $this->logIn(self::ADMIN);
        self::assertStringContainsString('471100', $this->renderList(self::STORAGE, $query)->html);
        self::assertTrue($this->get(RecordFilterConfigurationService::class)->canUserReadField('tt_content', 'l10n_source'));
    }

    #[Test]
    public function listedPageIsThePageCoreCheckedAccessForAcrossAlternativeViews(): void
    {
        $this->get(ConnectionPool::class)->getConnectionForTable('sys_category')
            ->insert('sys_category', ['pid' => 0, 'title' => 'Category on the root level']);
        $this->add('sys_category', 'onStorage', ['title' => 'Category on the storage page'], self::STORAGE);
        $this->logIn(self::EDITOR);

        foreach (['grid', 'compact', 'teaser'] as $viewMode) {
            $request = $this->createListRequest(self::STORAGE, ['displayMode' => $viewMode, 'table' => 'sys_category'])
                ->withQueryParams(['id' => self::STORAGE . 'abc', 'displayMode' => $viewMode, 'table' => 'sys_category']);
            $GLOBALS['TYPO3_REQUEST'] = $request;
            $html = (string)$this->get(RecordListController::class)->mainAction($request)->getBody();

            self::assertStringContainsString('Category on the storage page', $html, $viewMode);
            self::assertStringNotContainsString('Category on the root level', $html, $viewMode);
        }
    }

    #[Test]
    public function excludeImageFieldAndDescriptionFieldAreWithheldFromEnrichedRecord(): void
    {
        $pageUid = $this->add('pages', 'mediaPage', [
            'title' => 'Page With Exclude Media', 'abstract' => 'Hidden Abstract', 'doktype' => 1, 'hidden' => 0, 'perms_everybody' => 31,
        ], self::STORAGE);

        $fileadminDir = $this->instancePath . '/fileadmin';
        if (!is_dir($fileadminDir)) {
            mkdir($fileadminDir, 0775, true);
        }
        $pngBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=', true);
        self::assertIsString($pngBytes);
        file_put_contents($fileadminDir . '/secret.png', $pngBytes);

        $conn = $this->get(ConnectionPool::class)->getConnectionForTable('sys_file');
        $conn->insert('sys_file', [
            'pid' => 0, 'storage' => 1, 'identifier' => '/secret.png', 'identifier_hash' => sha1('/secret.png'),
            'folder_hash' => sha1('/'), 'extension' => 'png', 'mime_type' => 'image/png', 'name' => 'secret.png',
            'sha1' => sha1($pngBytes), 'size' => strlen($pngBytes),
        ]);
        $fileUid = (int)$conn->lastInsertId();
        $this->get(ConnectionPool::class)->getConnectionForTable('sys_file_reference')->insert('sys_file_reference', [
            'pid' => self::STORAGE, 'uid_local' => $fileUid, 'uid_foreign' => $pageUid, 'tablenames' => 'pages', 'fieldname' => 'media', 'sorting_foreign' => 1,
        ]);

        $editor = $this->logIn(self::EDITOR);
        $editor->groupData['tables_select'] = 'pages';
        $editor->groupData['non_exclude_fields'] = '';

        $row = $this->rawRows('pages', 'uid = ' . $pageUid)[0];
        $dataProvider = $this->get(RecordGridDataProvider::class);
        $enriched = $dataProvider->buildRecordDataFromRow('pages', $row, self::STORAGE);
        self::assertNull($enriched['description']);
        self::assertSame('', $enriched['imageField']);
        self::assertNull($enriched['thumbnail']);
        self::assertNull($enriched['thumbnailUrl']);

        $editor->groupData['non_exclude_fields'] = 'pages:abstract,pages:media';
        $granted = $dataProvider->buildRecordDataFromRow('pages', $row, self::STORAGE);
        self::assertSame('Hidden Abstract', $granted['description']);
        self::assertSame('media', $granted['imageField']);
        self::assertNotNull($granted['thumbnail']);
        self::assertIsString($granted['thumbnailUrl']);
        self::assertNotSame('', $granted['thumbnailUrl']);
    }

    #[Test]
    public function gridCardShowsTheConfiguredDescriptionOnceAndOnlyToUsersWhoMayReadIt(): void
    {
        // The shipped Page TSconfig sets descriptionField = abstract for pages.
        $this->add('pages', 'described', [
            'title' => 'Described page', 'abstract' => 'Card description text', 'doktype' => 1, 'hidden' => 0, 'perms_everybody' => 31,
        ], self::STORAGE);
        $this->setPageTsConfig(self::STORAGE, 'mod.web_list.table.pages.showFields = title,abstract,doktype');
        $query = ['table' => 'pages', 'displayMode' => 'grid'];

        $editor = $this->logIn(self::EDITOR);
        $editor->groupData['tables_select'] = 'pages';
        $editor->groupData['non_exclude_fields'] = 'pages:abstract';
        $html = $this->renderList(self::STORAGE, $query)->html;
        self::assertStringContainsString('<p class="gridview-card__description">Card description text</p>', $html);
        self::assertSame(1, substr_count($html, 'Card description text'));

        $editor->groupData['non_exclude_fields'] = '';
        $restricted = $this->renderList(self::STORAGE, $query)->html;
        self::assertStringContainsString('Described page', $restricted);
        self::assertStringNotContainsString('Card description text', $restricted);
        self::assertStringNotContainsString('gridview-card__description', $restricted);
    }

    #[Test]
    public function paginatorAndEventListenersReceiveOnlySanitizedRecordsWhileKeepingComputedFlags(): void
    {
        $hash = '$argon2i$v=19$m=65536,t=16,p=1$c2VjcmV0c2FsdA$paginatorleakedhash';
        $this->add('fe_users', 'secretUser', [
            'username' => 'public_user', 'name' => 'Secret Exclude Realname', 'password' => $hash, 'disable' => 1,
        ], self::STORAGE);

        $translatedStorageUid = $this->localizeRecord('pages', self::STORAGE, self::GERMAN);
        $this->modifyRecord('pages', $translatedStorageUid, ['title' => 'German Storage Title', 'abstract' => 'Secret Translated Page Abstract']);

        $parentUid = $this->add('tt_content', 'parentItem', [
            'header' => 'Public Parent', 'subheader' => 'Secret Parent Subheader', 'hidden' => 1, 'CType' => 'text',
        ], self::STORAGE);
        $translatedParentUid = $this->localizeRecord('tt_content', $parentUid, self::GERMAN);
        $this->modifyRecord('tt_content', $translatedParentUid, ['header' => 'Public German Translation', 'subheader' => 'Secret Translation Subheader']);

        $templateDir = $this->instancePath . '/fileadmin/custom_permission_probe/';
        if (!is_dir($templateDir)) {
            mkdir($templateDir, 0775, true);
        }
        file_put_contents($templateDir . 'ProbeView.html', <<<'FLUID'
<div id="probe-output">
    <f:for each="{tableData}" as="table">
        <f:for each="{table.records}" as="rec">
            <span class="rec-raw">{rec.rawRecord.name}|{rec.rawRecord.password}|{rec.rawRecord.subheader}|{rec.rawRecord.abstract}|{rec.hidden}|{rec.permissions.canToggleVisibility}</span>
            <f:for each="{rec.translations}" as="tr"><span class="tr-raw">{tr.rawRecord.subheader}</span></f:for>
        </f:for>
        <f:for each="{table.paginator.paginatedItems}" as="pRec"><span class="paginator-raw">{pRec.rawRecord.name}|{pRec.rawRecord.password}|{pRec.rawRecord.subheader}</span></f:for>
        <f:for each="{table.pagination.paginator.paginatedItems}" as="pgRec"><span class="pagination-raw">{pgRec.rawRecord.name}|{pgRec.rawRecord.password}|{pgRec.rawRecord.subheader}</span></f:for>
    </f:for>
    <f:for each="{copiedRecords}" as="cRec"><span class="copied-raw">{cRec.rawRecord.name}|{cRec.rawRecord.password}|{cRec.rawRecord.subheader}</span></f:for>
</div>
FLUID);

        $this->setPageTsConfig(self::STORAGE, "mod.web_list.viewMode.types.grid.template = ProbeView\nmod.web_list.viewMode.types.grid.templateRootPath = " . $templateDir);
        $this->get(ViewTypeRegistry::class)->clearCache();

        /** @var list<array<string, mixed>> $capturedEventRecords */
        $capturedEventRecords = [];
        /** @var list<array<string, mixed>> $capturedPaginatorRecords */
        $capturedPaginatorRecords = [];
        /** @var list<array<string, mixed>> $capturedPaginationRecords */
        $capturedPaginationRecords = [];

        $listener = static function (ModifyRecordViewVariablesEvent $event) use (&$capturedEventRecords, &$capturedPaginatorRecords, &$capturedPaginationRecords): void {
            $tableData = $event->getVariable('tableData');
            if (!is_array($tableData)) {
                return;
            }
            $copied = [];
            foreach ($tableData as $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                if (is_array($entry['records'] ?? null)) {
                    foreach ($entry['records'] as $rec) {
                        if (is_array($rec)) {
                            $capturedEventRecords[] = $rec;
                            $copied[] = $rec;
                        }
                    }
                }
                $paginator = $entry['paginator'] ?? null;
                if ($paginator instanceof PaginatorInterface) {
                    foreach ($paginator->getPaginatedItems() as $item) {
                        if (is_array($item)) {
                            $capturedPaginatorRecords[] = $item;
                        }
                    }
                }
                $pagination = $entry['pagination'] ?? null;
                if ($pagination instanceof SlidingWindowPagination) {
                    foreach ($pagination->getPaginator()->getPaginatedItems() as $item) {
                        if (is_array($item)) {
                            $capturedPaginationRecords[] = $item;
                        }
                    }
                }
            }
            $event->setVariable('copiedRecords', $copied);
        };

        $container = $this->get('service_container');
        self::assertInstanceOf(Container::class, $container);
        $serviceId = 'test.permission.probe.listener.' . bin2hex(random_bytes(4));
        $container->set($serviceId, $listener);
        $this->get(ListenerProvider::class)->addListener(ModifyRecordViewVariablesEvent::class, $serviceId);

        $editor = $this->logIn(self::EDITOR);
        $editor->groupData['tables_select'] = 'pages,fe_users,tt_content';
        $editor->groupData['tables_modify'] = 'fe_users,tt_content';
        $editor->groupData['explicit_allowdeny'] = 'tt_content:CType:text';
        $editor->groupData['non_exclude_fields'] = '';
        $editor->pushModuleData('records', ['languages' => [0, self::GERMAN]]);

        $rendered = $this->renderList(self::STORAGE, ['displayMode' => 'grid']);
        self::assertStringNotContainsString('Secret Exclude Realname', $rendered->html);
        self::assertStringNotContainsString('paginatorleakedhash', $rendered->html);
        self::assertStringNotContainsString('Secret Parent Subheader', $rendered->html);
        self::assertStringNotContainsString('Secret Translation Subheader', $rendered->html);
        self::assertStringNotContainsString('Secret Translated Page Abstract', $rendered->html);

        self::assertNotEmpty($capturedEventRecords);
        self::assertNotEmpty($capturedPaginatorRecords);
        self::assertNotEmpty($capturedPaginationRecords);
        $checkedTranslationSlots = 0;
        foreach ([$capturedEventRecords, $capturedPaginatorRecords, $capturedPaginationRecords] as $sourceRecords) {
            foreach ($sourceRecords as $rec) {
                $raw = is_array($rec['rawRecord'] ?? null) ? $rec['rawRecord'] : [];
                self::assertArrayNotHasKey('password', $raw);
                self::assertArrayNotHasKey('name', $raw);
                self::assertArrayNotHasKey('subheader', $raw);
                self::assertArrayNotHasKey('hidden', $raw);
                self::assertArrayNotHasKey('disable', $raw);
                if (is_array($rec['translations'] ?? null)) {
                    foreach ($rec['translations'] as $slot) {
                        if (is_array($slot) && is_array($slot['rawRecord'] ?? null)) {
                            $checkedTranslationSlots++;
                            self::assertArrayNotHasKey('subheader', $slot['rawRecord']);
                            self::assertArrayNotHasKey('hidden', $slot['rawRecord']);
                        }
                    }
                }
            }
        }
        self::assertGreaterThan(0, $checkedTranslationSlots);

        $ttContentEventRecords = array_values(array_filter(
            $capturedEventRecords,
            static fn(array $rec): bool => ($rec['tableName'] ?? null) === 'tt_content',
        ));
        self::assertCount(1, $ttContentEventRecords);
        self::assertTrue($ttContentEventRecords[0]['hidden'] ?? false);
        self::assertIsArray($ttContentEventRecords[0]['permissions'] ?? null);
        self::assertTrue($ttContentEventRecords[0]['permissions']['canEdit'] ?? false);
        self::assertFalse($ttContentEventRecords[0]['permissions']['canToggleVisibility'] ?? true);

        $capturedEventRecords = [];
        $editor->groupData['non_exclude_fields'] = 'tt_content:hidden';
        $this->renderList(self::STORAGE, ['displayMode' => 'grid', 'table' => 'tt_content']);
        self::assertCount(1, $capturedEventRecords);
        self::assertTrue($capturedEventRecords[0]['hidden'] ?? false);
        self::assertIsArray($capturedEventRecords[0]['permissions'] ?? null);
        self::assertTrue($capturedEventRecords[0]['permissions']['canEdit'] ?? false);
        self::assertTrue($capturedEventRecords[0]['permissions']['canToggleVisibility'] ?? false);
        self::assertArrayNotHasKey('subheader', is_array($capturedEventRecords[0]['rawRecord'] ?? null) ? $capturedEventRecords[0]['rawRecord'] : []);
    }

    #[Test]
    public function diffSourceAndCompositeFieldsAreDroppedFromDefaultAndTranslationRows(): void
    {
        $this->localizeRecord('pages', self::STORAGE, self::GERMAN);

        $pageUid = $this->add('pages', 'diffPage', [
            'title' => 'Public Diff Page', 'abstract' => 'Secret Page Diff Abstract', 'doktype' => 1, 'perms_everybody' => 31,
        ], self::STORAGE);
        $translatedPageUid = $this->localizeRecord('pages', $pageUid, self::GERMAN);
        $this->modifyRecord('pages', $translatedPageUid, ['title' => 'German Diff Page']);

        $contentUid = $this->add('tt_content', 'diffContent', [
            'header' => 'Public Diff Header', 'subheader' => 'Secret Content Diff Subheader',
            'pi_flexform' => '<T3FlexForms><data><sheet index="sDEF"><language index="lDEF"><field index="secretOption"><value index="vDEF">Secret FlexForm Payload</value></field></language></sheet></data></T3FlexForms>',
            'CType' => 'text',
        ], self::STORAGE);
        $translatedContentUid = $this->localizeRecord('tt_content', $contentUid, self::GERMAN);
        $this->modifyRecord('tt_content', $translatedContentUid, ['header' => 'German Diff Header']);

        $feUserUid = $this->add('fe_users', 'mfaUser', ['username' => 'mfa_user'], self::STORAGE);
        $this->get(ConnectionPool::class)->getConnectionForTable('fe_users')->update('fe_users', [
            'mfa' => '{"totp":{"secret":"SUPERSECRETTOTPKEY"}}',
            'uc' => 'a:1:{s:6:"secret";s:14:"SecretUcValue!";}',
        ], ['uid' => $feUserUid]);

        self::assertStringContainsString('Secret Content Diff Subheader', (string)($this->rawRows('tt_content', 'uid = ' . $translatedContentUid)[0]['l18n_diffsource'] ?? ''));
        self::assertStringContainsString('Secret Page Diff Abstract', (string)($this->rawRows('pages', 'uid = ' . $translatedPageUid)[0]['l10n_diffsource'] ?? ''));

        $templateDir = $this->instancePath . '/fileadmin/custom_diffsource_probe/';
        if (!is_dir($templateDir)) {
            mkdir($templateDir, 0775, true);
        }
        file_put_contents($templateDir . 'DiffProbeView.html', <<<'FLUID'
<div id="diff-probe-output">
    <f:for each="{tableData}" as="table">
        <f:for each="{table.records}" as="rec">
            <span class="row-dump">{rec.rawRecord.l18n_diffsource}|{rec.rawRecord.l10n_diffsource}|{rec.rawRecord.l10n_state}|{rec.rawRecord.pi_flexform}|{rec.rawRecord.mfa}|{rec.rawRecord.uc}</span>
            <f:for each="{rec.translations}" as="tr"><span class="tr-dump">{tr.rawRecord.l18n_diffsource}|{tr.rawRecord.l10n_diffsource}|{tr.rawRecord.l10n_state}|{tr.rawRecord.pi_flexform}</span></f:for>
        </f:for>
    </f:for>
</div>
FLUID);

        $this->setPageTsConfig(self::STORAGE, "mod.web_list.viewMode.types.grid.template = DiffProbeView\nmod.web_list.viewMode.types.grid.templateRootPath = " . $templateDir);
        $this->get(ViewTypeRegistry::class)->clearCache();

        $capture = new class {
            /** @var list<array<string, mixed>> */
            private array $records = [];

            /** @param array<string, mixed> $record */
            public function add(array $record): void
            {
                $this->records[] = $record;
            }

            public function reset(): void
            {
                $this->records = [];
            }

            /** @return list<array<string, mixed>> */
            public function all(): array
            {
                return $this->records;
            }
        };
        $listener = static function (ModifyRecordViewVariablesEvent $event) use ($capture): void {
            $tableData = $event->getVariable('tableData');
            if (!is_array($tableData)) {
                return;
            }
            foreach ($tableData as $entry) {
                if (!is_array($entry) || !is_array($entry['records'] ?? null)) {
                    continue;
                }
                foreach ($entry['records'] as $rec) {
                    if (is_array($rec)) {
                        /** @var array<string, mixed> $rec */
                        $capture->add($rec);
                    }
                }
            }
        };

        $container = $this->get('service_container');
        self::assertInstanceOf(Container::class, $container);
        $serviceId = 'test.diffsource.probe.listener.' . bin2hex(random_bytes(4));
        $container->set($serviceId, $listener);
        $this->get(ListenerProvider::class)->addListener(ModifyRecordViewVariablesEvent::class, $serviceId);

        foreach ([self::EDITOR, self::ADMIN] as $userUid) {
            $capture->reset();
            $user = $this->logIn($userUid);
            if ($userUid === self::EDITOR) {
                $user->groupData['tables_select'] = 'pages,tt_content,fe_users';
                $user->groupData['non_exclude_fields'] = '';
            }
            $user->pushModuleData('records', ['languages' => [0, self::GERMAN]]);

            $rendered = $this->renderList(self::STORAGE, ['displayMode' => 'grid']);
            self::assertStringNotContainsString('Secret Content Diff Subheader', $rendered->html);
            self::assertStringNotContainsString('Secret Page Diff Abstract', $rendered->html);
            self::assertStringNotContainsString('Secret FlexForm Payload', $rendered->html);
            self::assertStringNotContainsString('SUPERSECRETTOTPKEY', $rendered->html);
            self::assertStringNotContainsString('SecretUcValue!', $rendered->html);

            $capturedRecords = $capture->all();
            self::assertNotEmpty($capturedRecords);
            $checkedTranslations = 0;
            foreach ($capturedRecords as $rec) {
                $raw = is_array($rec['rawRecord'] ?? null) ? $rec['rawRecord'] : [];
                self::assertArrayNotHasKey('l18n_diffsource', $raw);
                self::assertArrayNotHasKey('l10n_diffsource', $raw);
                self::assertArrayNotHasKey('l10n_state', $raw);
                self::assertArrayNotHasKey('pi_flexform', $raw);
                self::assertArrayNotHasKey('mfa', $raw);
                self::assertArrayNotHasKey('uc', $raw);
                if (is_array($rec['translations'] ?? null)) {
                    foreach ($rec['translations'] as $slot) {
                        if (is_array($slot) && is_array($slot['rawRecord'] ?? null)) {
                            $checkedTranslations++;
                            self::assertArrayNotHasKey('l18n_diffsource', $slot['rawRecord']);
                            self::assertArrayNotHasKey('l10n_diffsource', $slot['rawRecord']);
                            self::assertArrayNotHasKey('l10n_state', $slot['rawRecord']);
                            self::assertArrayNotHasKey('pi_flexform', $slot['rawRecord']);
                        }
                    }
                }
            }
            self::assertGreaterThan(0, $checkedTranslations);
        }
    }

    #[Test]
    public function actionPermissionFlagsMatchCoreRulesForShowHistoryOwnUserAndUnversionedWorkspaceTables(): void
    {
        $enrichment = $this->get(RecordViewEnrichmentService::class);
        $makeContext = function (int $pageId): RecordViewEnrichmentContext {
            $pageContext = $this->createListRequest($pageId)->getAttribute('pageContext');
            self::assertInstanceOf(PageContext::class, $pageContext);

            return new RecordViewEnrichmentContext($pageContext, 'grid');
        };

        $contentUid = $this->add('tt_content', 'permContent', ['header' => 'Perm Item', 'CType' => 'text'], self::STORAGE);
        $plainUid = $this->add(self::PLAIN_TABLE, 'permPlain', ['title' => 'Plain Item'], self::STORAGE);

        // 1. options.showHistory = 0 and options.disableDelete.
        $this->get(ConnectionPool::class)->getConnectionForTable('be_users')->update(
            'be_users',
            ['TSconfig' => "options.showHistory = 0\noptions.disableDelete.tt_content = 1\n"],
            ['uid' => self::ADMIN],
        );
        $this->logIn(self::ADMIN);
        $adminContentPerms = $enrichment->computeRecordPermissions('tt_content', $this->rawRows('tt_content', 'uid = ' . $contentUid)[0], $makeContext(self::STORAGE));
        self::assertFalse($adminContentPerms['canHistory']);
        self::assertFalse($adminContentPerms['canDelete']);
        self::assertTrue($adminContentPerms['canEdit']);

        // 2. Own be_users record cannot be hidden or deleted, while another user can.
        $rootContext = $makeContext(0);
        $ownUserPerms = $enrichment->computeRecordPermissions('be_users', $this->rawRows('be_users', 'uid = ' . self::ADMIN)[0], $rootContext);
        $otherUserPerms = $enrichment->computeRecordPermissions('be_users', $this->rawRows('be_users', 'uid = ' . self::EDITOR)[0], $rootContext);
        self::assertFalse($ownUserPerms['canToggleVisibility']);
        self::assertFalse($ownUserPerms['canDelete']);
        self::assertTrue($ownUserPerms['canEdit']);
        self::assertTrue($otherUserPerms['canToggleVisibility']);
        self::assertTrue($otherUserPerms['canDelete']);

        // 3. Unversioned table cannot be edited in a workspace (editor or admin), and bulk edit matches readOnly/workspace rules.
        $plainRow = $this->rawRows(self::PLAIN_TABLE, 'uid = ' . $plainUid)[0];
        $this->logIn(self::EDITOR);
        $editorLivePerms = $enrichment->computeRecordPermissions(self::PLAIN_TABLE, $plainRow, $makeContext(self::STORAGE));
        self::assertTrue($editorLivePerms['canEdit']);
        self::assertTrue($editorLivePerms['canToggleVisibility']);
        self::assertTrue($editorLivePerms['canHistory']);

        $this->switchWorkspace(self::WORKSPACE);
        $editorWsPerms = $enrichment->computeRecordPermissions(self::PLAIN_TABLE, $plainRow, $makeContext(self::STORAGE));
        self::assertFalse($editorWsPerms['canEdit']);
        self::assertFalse($editorWsPerms['canDelete']);
        self::assertFalse($editorWsPerms['canToggleVisibility']);
        self::assertFalse($editorWsPerms['canHistory']);
        self::assertFalse($editorWsPerms['canCopy']);
        self::assertTrue($editorWsPerms['canShowInfo']);

        $this->logIn(self::ADMIN);
        $this->switchWorkspace(self::WORKSPACE);
        $adminWsPerms = $enrichment->computeRecordPermissions(self::PLAIN_TABLE, $plainRow, $makeContext(self::STORAGE));
        self::assertFalse($adminWsPerms['canEdit']);
        self::assertFalse($adminWsPerms['canDelete']);
        self::assertFalse($adminWsPerms['canToggleVisibility']);
        self::assertFalse($adminWsPerms['canHistory']);

        $sortingFactory = $this->get(ListSortingViewFactory::class);
        $request = $this->createListRequest(self::STORAGE, ['displayMode' => 'compact', 'table' => self::PLAIN_TABLE]);
        $columns = [['field' => 'title', 'label' => 'Title', 'type' => 'input', 'isLabelField' => true]];
        self::assertNull($sortingFactory->buildBulkEditHeader(self::PLAIN_TABLE, $columns, self::STORAGE, 'compact', $request, true));

        $this->switchWorkspace(0);
        self::assertNotNull($sortingFactory->buildBulkEditHeader(self::PLAIN_TABLE, $columns, self::STORAGE, 'compact', $request, true));

        $originalTca = $GLOBALS['TCA'];
        $GLOBALS['TCA'][self::PLAIN_TABLE]['ctrl']['readOnly'] = true;
        $this->get(TcaSchemaFactory::class)->rebuild($GLOBALS['TCA']);
        try {
            self::assertNull($sortingFactory->buildBulkEditHeader(self::PLAIN_TABLE, $columns, self::STORAGE, 'compact', $request, true));
        } finally {
            $GLOBALS['TCA'] = $originalTca;
            $this->get(TcaSchemaFactory::class)->rebuild($originalTca);
        }
    }
}
