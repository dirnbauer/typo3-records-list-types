<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Tests\Functional\Controller;

use PHPUnit\Framework\Attributes\DataProvider;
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
 * expose values of exclude fields or raw passwords the backend user may not read.
 */
final class RecordFieldPermissionTest extends AbstractRecordFilterTestCase
{
    #[Test]
    public function teaserViewHidesUnreadablePagesAbstractAndShowsItWhenGranted(): void
    {
        $this->add('pages', 'secretPage', [
            'title' => 'Public Page Title',
            'abstract' => 'Confidential Page Abstract',
            'description' => 'Confidential Page Description',
            'doktype' => 1,
            'perms_everybody' => 31,
        ], self::STORAGE);

        $editor = $this->logIn(self::EDITOR);
        $editor->groupData['tables_select'] = 'pages,tt_content,fe_users';
        $editor->groupData['non_exclude_fields'] = '';

        $restricted = $this->renderList(self::STORAGE, [
            'table' => 'pages',
            'displayMode' => 'teaser',
        ]);
        self::assertStringContainsString('Public Page Title', $restricted->html);
        self::assertStringNotContainsString('Confidential Page Abstract', $restricted->html);
        self::assertStringNotContainsString('Confidential Page Description', $restricted->html);

        $editor->groupData['non_exclude_fields'] = 'pages:abstract';
        $granted = $this->renderList(self::STORAGE, [
            'table' => 'pages',
            'displayMode' => 'teaser',
        ]);
        self::assertStringContainsString('Public Page Title', $granted->html);
        self::assertStringContainsString('Confidential Page Abstract', $granted->html);
    }

    #[Test]
    #[DataProvider('tcaColumnViewModes')]
    public function gridAndCompactViewsHideExcludeFieldsFromShowFieldsAndUserDisplayFields(string $viewMode): void
    {
        $this->setPageTsConfig(self::STORAGE, "mod.web_list.table.tt_content.showFields = header,subheader,bodytext\n");
        $this->add('tt_content', 'item', [
            'header' => 'Public Heading',
            'subheader' => 'Secret Subheader Value',
            'bodytext' => 'Public Bodytext Value',
            'CType' => 'text',
        ], self::STORAGE);

        $editor = $this->logIn(self::EDITOR);
        $editor->groupData['tables_select'] = 'pages,tt_content';
        $editor->groupData['non_exclude_fields'] = '';
        $editor->pushModuleData('list/displayFields', ['tt_content' => ['header', 'subheader', 'bodytext']]);

        $restricted = $this->renderList(self::STORAGE, [
            'table' => 'tt_content',
            'displayMode' => $viewMode,
        ]);
        self::assertStringContainsString('Public Heading', $restricted->html);
        self::assertStringContainsString('Public Bodytext Value', $restricted->html);
        self::assertStringNotContainsString('Secret Subheader Value', $restricted->html);

        $editor->groupData['non_exclude_fields'] = 'tt_content:subheader';
        $granted = $this->renderList(self::STORAGE, [
            'table' => 'tt_content',
            'displayMode' => $viewMode,
        ]);
        self::assertStringContainsString('Secret Subheader Value', $granted->html);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function tcaColumnViewModes(): iterable
    {
        yield 'grid' => ['grid'];
        yield 'compact' => ['compact'];
    }

    #[Test]
    public function creationAndChangeDateStaySortableAndShownWhenTheirColumnsArePassthrough(): void
    {
        $alpha = $this->add(self::PLAIN_TABLE, 'alpha', ['title' => 'Alpha']);
        $beta = $this->add(self::PLAIN_TABLE, 'beta', ['title' => 'Beta']);
        $gamma = $this->add(self::PLAIN_TABLE, 'gamma', ['title' => 'Gamma']);
        $connection = $this->get(ConnectionPool::class)->getConnectionForTable(self::PLAIN_TABLE);
        $connection->update(self::PLAIN_TABLE, ['crdate' => 3000], ['uid' => $alpha]);
        $connection->update(self::PLAIN_TABLE, ['crdate' => 1000], ['uid' => $beta]);
        $connection->update(self::PLAIN_TABLE, ['crdate' => 2000], ['uid' => $gamma]);

        // Many tables declare the two dates as passthrough columns only to map them (Extbase).
        $originalTca = $GLOBALS['TCA'];
        foreach (['crdate', 'tstamp'] as $field) {
            $GLOBALS['TCA'][self::PLAIN_TABLE]['columns'][$field] = ['label' => $field, 'config' => ['type' => 'passthrough']];
        }
        $this->get(TcaSchemaFactory::class)->rebuild($GLOBALS['TCA']);

        try {
            foreach ([self::ADMIN, self::EDITOR] as $userUid) {
                $this->logIn($userUid);

                self::assertContains(
                    'crdate',
                    array_column($this->get(RecordGridDataProvider::class)->getSortableFields(self::PLAIN_TABLE), 'field'),
                    'The creation date is offered for sorting to user ' . $userUid . '.',
                );
                self::assertContains(
                    'crdate',
                    array_column($this->get(RecordDisplayColumnResolver::class)->getTeaserDisplayColumns(self::PLAIN_TABLE), 'field'),
                    'The Teaser view keeps its date line for user ' . $userUid . '.',
                );

                $sorted = $this->renderList(self::STORAGE, [
                    'displayMode' => 'compact',
                    'table' => self::PLAIN_TABLE,
                    'sortingMode' => [self::PLAIN_TABLE => 'field'],
                    'sort' => [self::PLAIN_TABLE => ['field' => 'crdate', 'direction' => 'asc']],
                ]);
                self::assertSame(
                    [$beta, $gamma, $alpha],
                    $sorted->uids(self::PLAIN_TABLE),
                    'Sorting by creation date is applied for user ' . $userUid . '.',
                );
            }
        } finally {
            $GLOBALS['TCA'] = $originalTca;
            $this->get(TcaSchemaFactory::class)->rebuild($originalTca);
        }
    }

    #[Test]
    public function passthroughFieldIsNoTitleDescriptionOrFilterFieldForAnEditor(): void
    {
        $this->setPageTsConfig(self::STORAGE, <<<'TS'
mod.web_list.gridView.table.tt_content {
    titleField = l10n_source
    descriptionField = l10n_source
}
TS);
        $uid = $this->add('tt_content', 'record', ['header' => 'Shown title', 'CType' => 'text']);
        $this->get(ConnectionPool::class)->getConnectionForTable('tt_content')
            ->update('tt_content', ['l10n_source' => 471100], ['uid' => $uid]);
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
    #[DataProvider('alternativeViewModes')]
    public function listedPageIsThePageCoreCheckedAccessFor(string $viewMode): void
    {
        $this->get(ConnectionPool::class)->getConnectionForTable('sys_category')
            ->insert('sys_category', ['pid' => 0, 'title' => 'Category on the root level']);
        $this->add('sys_category', 'onStorage', ['title' => 'Category on the storage page'], self::STORAGE);
        $this->logIn(self::EDITOR);

        // Core casts "10abc" to page 10 and checks access there; the list must show that page.
        $request = $this->createListRequest(self::STORAGE, ['displayMode' => $viewMode, 'table' => 'sys_category']);
        $request = $request->withQueryParams(['id' => self::STORAGE . 'abc', 'displayMode' => $viewMode, 'table' => 'sys_category']);
        $GLOBALS['TYPO3_REQUEST'] = $request;
        $html = (string)$this->get(RecordListController::class)->mainAction($request)->getBody();

        self::assertStringContainsString('Category on the storage page', $html);
        self::assertStringNotContainsString(
            'Category on the root level',
            $html,
            'An editor never gets the records of the root level listed.',
        );
    }

    #[Test]
    public function configuredExcludeTitleFieldFallsBackToTcaLabel(): void
    {
        // Default page.tsconfig sets mod.web_list.gridView.table.fe_users.titleField = name,
        // and fe_users.name is an exclude field while ctrl.label is username.
        $this->add('fe_users', 'alice', [
            'username' => 'alice_login',
            'name' => 'Alice Secret Realname',
            'email' => 'alice.secret@example.test',
        ], self::STORAGE);

        $editor = $this->logIn(self::EDITOR);
        $editor->groupData['tables_select'] = 'pages,fe_users';
        $editor->groupData['non_exclude_fields'] = '';

        foreach (['grid', 'teaser'] as $mode) {
            $restricted = $this->renderList(self::STORAGE, [
                'table' => 'fe_users',
                'displayMode' => $mode,
            ]);
            self::assertStringContainsString('alice_login', $restricted->html);
            self::assertStringNotContainsString('Alice Secret Realname', $restricted->html);
            self::assertStringNotContainsString('alice.secret@example.test', $restricted->html);
        }

        $editor->groupData['non_exclude_fields'] = 'fe_users:name';
        $granted = $this->renderList(self::STORAGE, [
            'table' => 'fe_users',
            'displayMode' => 'grid',
        ]);
        self::assertStringContainsString('Alice Secret Realname', $granted->html);
    }

    #[Test]
    public function recordTitleFollowsCoreLabelAltWhenPrimaryLabelIsEmpty(): void
    {
        $this->add('tt_content', 'altLabelItem', [
            'header' => '',
            'bodytext' => 'Fallback Bodytext Title',
            'CType' => 'text',
        ], self::STORAGE);

        $rendered = $this->renderList(self::STORAGE, [
            'table' => 'tt_content',
            'displayMode' => 'grid',
        ]);

        self::assertStringContainsString('data-record-title="Fallback Bodytext Title"', $rendered->html);
    }

    #[Test]
    public function teaserAndDatetimeResolveFirstReadableCandidate(): void
    {
        $editor = $this->logIn(self::EDITOR);
        $editor->groupData['tables_select'] = 'pages,tt_content';
        $editor->groupData['non_exclude_fields'] = '';

        $resolver = $this->get(RecordDisplayColumnResolver::class);

        // On pages: abstract & description are exclude fields; starttime is an exclude field -> datetime falls back to crdate, teaser is omitted.
        $pageCols = $resolver->getSpecificDisplayColumns('pages', ['label', 'datetime', 'teaser']);
        $pageFieldNames = array_column($pageCols, 'field');
        self::assertSame(['title', 'crdate'], $pageFieldNames);

        // Grant pages:description (leaving pages:abstract denied) -> teaser picks description.
        $editor->groupData['non_exclude_fields'] = 'pages:description';
        $pageColsGranted = $resolver->getSpecificDisplayColumns('pages', ['label', 'datetime', 'teaser']);
        self::assertSame(['title', 'crdate', 'description'], array_column($pageColsGranted, 'field'));

        // On tt_content: date & starttime are exclude fields -> datetime falls back to crdate; bodytext is readable -> teaser picks bodytext.
        $editor->groupData['non_exclude_fields'] = '';
        $contentCols = $resolver->getSpecificDisplayColumns('tt_content', ['label', 'datetime', 'teaser']);
        self::assertSame(['header', 'crdate', 'bodytext'], array_column($contentCols, 'field'));
    }

    #[Test]
    public function sortableFieldsAndSortingQueryDoNotExposeOrSortByExcludeFields(): void
    {
        $this->add('pages', 'pageA', ['title' => 'Alpha Page', 'abstract' => 'Zebra Secret', 'doktype' => 1, 'perms_everybody' => 31], self::STORAGE);
        $this->add('pages', 'pageB', ['title' => 'Beta Page', 'abstract' => 'Aardvark Secret', 'doktype' => 1, 'perms_everybody' => 31], self::STORAGE);

        $editor = $this->logIn(self::EDITOR);
        $editor->groupData['tables_select'] = 'pages';
        $editor->groupData['non_exclude_fields'] = '';

        $dataProvider = $this->get(RecordGridDataProvider::class);
        $sortableFieldNames = array_column($dataProvider->getSortableFields('pages'), 'field');
        self::assertNotContains('abstract', $sortableFieldNames);
        self::assertNotContains('description', $sortableFieldNames);

        // Even with a crafted sort[pages][field]=abstract URL, the order must not change to Aardvark-before-Zebra.
        $defaultOrder = $this->renderList(self::STORAGE, [
            'table' => 'pages',
            'displayMode' => 'grid',
        ])->uids('pages');

        $craftedOrder = $this->renderList(self::STORAGE, [
            'table' => 'pages',
            'displayMode' => 'grid',
            'sortingMode' => ['pages' => 'field'],
            'sort' => ['pages' => ['field' => 'abstract', 'direction' => 'asc']],
        ])->uids('pages');

        self::assertSame($defaultOrder, $craftedOrder);
    }

    #[Test]
    public function excludeImageFieldAndDescriptionFieldAreWithheldFromEnrichedRecord(): void
    {
        $pageUid = $this->add('pages', 'mediaPage', [
            'title' => 'Page With Exclude Media',
            'abstract' => 'Hidden Abstract',
            'doktype' => 1,
            'hidden' => 0,
            'perms_everybody' => 31,
        ], self::STORAGE);

        // Create a tiny real 1x1 PNG in fileadmin so FAL thumbnail processing succeeds when granted.
        $fileadminDir = $this->instancePath . '/fileadmin';
        if (!is_dir($fileadminDir)) {
            mkdir($fileadminDir, 0775, true);
        }
        $pngBytes = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',
            true,
        );
        self::assertIsString($pngBytes);
        file_put_contents($fileadminDir . '/secret.png', $pngBytes);

        // Seed a sys_file and sys_file_reference on pages.media (exclude field).
        $conn = $this->get(ConnectionPool::class)->getConnectionForTable('sys_file');
        $conn->insert('sys_file', [
            'pid' => 0,
            'storage' => 1,
            'identifier' => '/secret.png',
            'identifier_hash' => sha1('/secret.png'),
            'folder_hash' => sha1('/'),
            'extension' => 'png',
            'mime_type' => 'image/png',
            'name' => 'secret.png',
            'sha1' => sha1($pngBytes),
            'size' => strlen($pngBytes),
        ]);
        $fileUid = (int)$conn->lastInsertId();
        $this->get(ConnectionPool::class)->getConnectionForTable('sys_file_reference')->insert('sys_file_reference', [
            'pid' => self::STORAGE,
            'uid_local' => $fileUid,
            'uid_foreign' => $pageUid,
            'tablenames' => 'pages',
            'fieldname' => 'media',
            'sorting_foreign' => 1,
        ]);

        $editor = $this->logIn(self::EDITOR);
        $editor->groupData['tables_select'] = 'pages';
        $editor->groupData['non_exclude_fields'] = '';

        $rows = $this->rawRows('pages', 'uid = ' . $pageUid);
        self::assertCount(1, $rows);
        $row = $rows[0];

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
    public function passwordFieldIsMaskedInDisplayValuesAndExcludedFromSorting(): void
    {
        $hash = '$argon2i$v=19$m=65536,t=16,p=1$c2VjcmV0c2FsdA$secretpasswordhashvalue';
        $this->add('fe_users', 'pwUser', [
            'username' => 'pw_user',
            'password' => $hash,
        ], self::STORAGE);

        $editor = $this->logIn(self::EDITOR);
        $editor->groupData['tables_select'] = 'pages,fe_users';
        $editor->groupData['non_exclude_fields'] = '';
        $editor->pushModuleData('list/displayFields', ['fe_users' => ['username', 'password']]);

        $dataProvider = $this->get(RecordGridDataProvider::class);
        self::assertNotContains('password', array_column($dataProvider->getSortableFields('fe_users'), 'field'));

        $rendered = $this->renderList(self::STORAGE, [
            'table' => 'fe_users',
            'displayMode' => 'compact',
        ]);
        self::assertStringContainsString('pw_user', $rendered->html);
        self::assertStringNotContainsString($hash, $rendered->html);
        self::assertStringNotContainsString('secretpasswordhashvalue', $rendered->html);
    }

    #[Test]
    public function paginatorAndEventListenersReceiveOnlySanitizedRecordsWhileKeepingComputedFlags(): void
    {
        $hash = '$argon2i$v=19$m=65536,t=16,p=1$c2VjcmV0c2FsdA$paginatorleakedhash';
        $this->add('fe_users', 'secretUser', [
            'username' => 'public_user',
            'name' => 'Secret Exclude Realname',
            'password' => $hash,
            'disable' => 1,
        ], self::STORAGE);

        $translatedStorageUid = $this->localizeRecord('pages', self::STORAGE, self::GERMAN);
        $this->modifyRecord('pages', $translatedStorageUid, [
            'title' => 'German Storage Title',
            'abstract' => 'Secret Translated Page Abstract',
        ]);

        $parentUid = $this->add('tt_content', 'parentItem', [
            'header' => 'Public Parent',
            'subheader' => 'Secret Parent Subheader',
            'hidden' => 1,
            'CType' => 'text',
        ], self::STORAGE);
        $translatedParentUid = $this->localizeRecord('tt_content', $parentUid, self::GERMAN);
        $this->modifyRecord('tt_content', $translatedParentUid, [
            'header' => 'Public German Translation',
            'subheader' => 'Secret Translation Subheader',
        ]);

        // Install a custom template that reads records through every reachable
        // path: table.records, table.paginator.paginatedItems,
        // table.pagination.paginator.paginatedItems, and a listener-copied variable.
        $templateDir = $this->instancePath . '/fileadmin/custom_permission_probe/';
        if (!is_dir($templateDir)) {
            mkdir($templateDir, 0775, true);
        }
        file_put_contents($templateDir . 'ProbeView.html', <<<'FLUID'
<div id="probe-output">
    <f:for each="{tableData}" as="table">
        <f:for each="{table.records}" as="rec">
            <span class="rec-raw">{rec.rawRecord.name}|{rec.rawRecord.password}|{rec.rawRecord.subheader}|{rec.rawRecord.abstract}|{rec.hidden}|{rec.permissions.canToggleVisibility}</span>
            <f:for each="{rec.translations}" as="tr">
                <span class="tr-raw">{tr.rawRecord.subheader}</span>
            </f:for>
        </f:for>
        <f:for each="{table.paginator.paginatedItems}" as="pRec">
            <span class="paginator-raw">{pRec.rawRecord.name}|{pRec.rawRecord.password}|{pRec.rawRecord.subheader}</span>
        </f:for>
        <f:for each="{table.pagination.paginator.paginatedItems}" as="pgRec">
            <span class="pagination-raw">{pgRec.rawRecord.name}|{pgRec.rawRecord.password}|{pgRec.rawRecord.subheader}</span>
        </f:for>
    </f:for>
    <f:for each="{copiedRecords}" as="cRec">
        <span class="copied-raw">{cRec.rawRecord.name}|{cRec.rawRecord.password}|{cRec.rawRecord.subheader}</span>
    </f:for>
</div>
FLUID);

        $this->setPageTsConfig(
            self::STORAGE,
            "mod.web_list.viewMode.types.grid.template = ProbeView\n"
            . 'mod.web_list.viewMode.types.grid.templateRootPath = ' . $templateDir,
        );
        $this->get(ViewTypeRegistry::class)->clearCache();

        /** @var list<array<string, mixed>> $capturedEventRecords */
        $capturedEventRecords = [];
        /** @var list<array<string, mixed>> $capturedPaginatorRecords */
        $capturedPaginatorRecords = [];
        /** @var list<array<string, mixed>> $capturedPaginationRecords */
        $capturedPaginationRecords = [];

        $listener = static function (ModifyRecordViewVariablesEvent $event) use (
            &$capturedEventRecords,
            &$capturedPaginatorRecords,
            &$capturedPaginationRecords,
        ): void {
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

        $rendered = $this->renderList(self::STORAGE, [
            'displayMode' => 'grid',
        ]);

        // Template output must not leak exclude fields or password hashes via any path.
        self::assertStringNotContainsString('Secret Exclude Realname', $rendered->html);
        self::assertStringNotContainsString('paginatorleakedhash', $rendered->html);
        self::assertStringNotContainsString('Secret Parent Subheader', $rendered->html);
        self::assertStringNotContainsString('Secret Translation Subheader', $rendered->html);
        self::assertStringNotContainsString('Secret Translated Page Abstract', $rendered->html);

        // Event listener itself must have received sanitized records everywhere.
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

        // Visibility and permission flags were computed from the full row before sanitation.
        $ttContentEventRecords = array_values(array_filter(
            $capturedEventRecords,
            static fn(array $rec): bool => ($rec['tableName'] ?? null) === 'tt_content',
        ));
        self::assertCount(1, $ttContentEventRecords);
        self::assertTrue($ttContentEventRecords[0]['hidden'] ?? false);
        self::assertIsArray($ttContentEventRecords[0]['permissions'] ?? null);
        self::assertTrue($ttContentEventRecords[0]['permissions']['canEdit'] ?? false);
        self::assertFalse($ttContentEventRecords[0]['permissions']['canToggleVisibility'] ?? true);

        // Granting tt_content:hidden enables canToggleVisibility while still hiding subheader.
        $capturedEventRecords = [];
        $editor->groupData['non_exclude_fields'] = 'tt_content:hidden';
        $this->renderList(self::STORAGE, [
            'displayMode' => 'grid',
            'table' => 'tt_content',
        ]);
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
        // Localize STORAGE page and add a default-language tt_content + subpage
        // with restricted exclude fields, then localize both via DataHandler so
        // TYPO3 populates l18n_diffsource / l10n_diffsource with the full default JSON.
        $this->localizeRecord('pages', self::STORAGE, self::GERMAN);

        $pageUid = $this->add('pages', 'diffPage', [
            'title' => 'Public Diff Page',
            'abstract' => 'Secret Page Diff Abstract',
            'doktype' => 1,
            'perms_everybody' => 31,
        ], self::STORAGE);
        $translatedPageUid = $this->localizeRecord('pages', $pageUid, self::GERMAN);
        $this->modifyRecord('pages', $translatedPageUid, ['title' => 'German Diff Page']);

        $contentUid = $this->add('tt_content', 'diffContent', [
            'header' => 'Public Diff Header',
            'subheader' => 'Secret Content Diff Subheader',
            'pi_flexform' => '<T3FlexForms><data><sheet index="sDEF"><language index="lDEF"><field index="secretOption"><value index="vDEF">Secret FlexForm Payload</value></field></language></sheet></data></T3FlexForms>',
            'CType' => 'text',
        ], self::STORAGE);
        $translatedContentUid = $this->localizeRecord('tt_content', $contentUid, self::GERMAN);
        $this->modifyRecord('tt_content', $translatedContentUid, ['header' => 'German Diff Header']);

        $feUserUid = $this->add('fe_users', 'mfaUser', [
            'username' => 'mfa_user',
        ], self::STORAGE);
        $this->get(ConnectionPool::class)->getConnectionForTable('fe_users')->update(
            'fe_users',
            [
                'mfa' => '{"totp":{"secret":"SUPERSECRETTOTPKEY"}}',
                'uc' => 'a:1:{s:6:"secret";s:14:"SecretUcValue!";}',
            ],
            ['uid' => $feUserUid],
        );

        // Sanity-check that TYPO3 DataHandler actually stored the restricted values in diffsource.
        $rawTranslatedContent = $this->rawRows('tt_content', 'uid = ' . $translatedContentUid);
        self::assertCount(1, $rawTranslatedContent);
        self::assertStringContainsString('Secret Content Diff Subheader', (string)($rawTranslatedContent[0]['l18n_diffsource'] ?? ''));

        $rawTranslatedPage = $this->rawRows('pages', 'uid = ' . $translatedPageUid);
        self::assertCount(1, $rawTranslatedPage);
        self::assertStringContainsString('Secret Page Diff Abstract', (string)($rawTranslatedPage[0]['l10n_diffsource'] ?? ''));

        $templateDir = $this->instancePath . '/fileadmin/custom_diffsource_probe/';
        if (!is_dir($templateDir)) {
            mkdir($templateDir, 0775, true);
        }
        file_put_contents($templateDir . 'DiffProbeView.html', <<<'FLUID'
<div id="diff-probe-output">
    <f:for each="{tableData}" as="table">
        <f:for each="{table.records}" as="rec">
            <span class="row-dump">{rec.rawRecord.l18n_diffsource}|{rec.rawRecord.l10n_diffsource}|{rec.rawRecord.l10n_state}|{rec.rawRecord.pi_flexform}|{rec.rawRecord.mfa}|{rec.rawRecord.uc}</span>
            <f:for each="{rec.translations}" as="tr">
                <span class="tr-dump">{tr.rawRecord.l18n_diffsource}|{tr.rawRecord.l10n_diffsource}|{tr.rawRecord.l10n_state}|{tr.rawRecord.pi_flexform}</span>
            </f:for>
        </f:for>
    </f:for>
</div>
FLUID);

        $this->setPageTsConfig(
            self::STORAGE,
            "mod.web_list.viewMode.types.grid.template = DiffProbeView\n"
            . 'mod.web_list.viewMode.types.grid.templateRootPath = ' . $templateDir,
        );
        $this->get(ViewTypeRegistry::class)->clearCache();

        $capture = new class {
            /** @var list<array<string, mixed>> */
            private array $records = [];

            /**
             * @param array<string, mixed> $record
             */
            public function add(array $record): void
            {
                $this->records[] = $record;
            }

            public function reset(): void
            {
                $this->records = [];
            }

            /**
             * @return list<array<string, mixed>>
             */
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

        // Verify for both restricted editor and admin: diffsource, l10n_state, pi_flexform, mfa and uc are stripped.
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

        // 1. Admin with options.showHistory = 0 must not receive canHistory (nor disableDelete).
        $this->get(ConnectionPool::class)->getConnectionForTable('be_users')->update(
            'be_users',
            ['TSconfig' => "options.showHistory = 0\noptions.disableDelete.tt_content = 1\n"],
            ['uid' => self::ADMIN],
        );
        $this->logIn(self::ADMIN);
        $contentRow = $this->rawRows('tt_content', 'uid = ' . $contentUid)[0];
        $adminContentPerms = $enrichment->computeRecordPermissions('tt_content', $contentRow, $makeContext(self::STORAGE));
        self::assertFalse($adminContentPerms['canHistory']);
        self::assertFalse($adminContentPerms['canDelete']);
        self::assertTrue($adminContentPerms['canEdit']);

        // 2. Admin viewing their own be_users record must not receive canToggleVisibility or canDelete,
        //    while another backend user record still has both.
        $rootContext = $makeContext(0);
        $ownUserRow = $this->rawRows('be_users', 'uid = ' . self::ADMIN)[0];
        $otherUserRow = $this->rawRows('be_users', 'uid = ' . self::EDITOR)[0];
        $ownUserPerms = $enrichment->computeRecordPermissions('be_users', $ownUserRow, $rootContext);
        $otherUserPerms = $enrichment->computeRecordPermissions('be_users', $otherUserRow, $rootContext);
        self::assertFalse($ownUserPerms['canToggleVisibility']);
        self::assertFalse($ownUserPerms['canDelete']);
        self::assertTrue($ownUserPerms['canEdit']);
        self::assertTrue($otherUserPerms['canToggleVisibility']);
        self::assertTrue($otherUserPerms['canDelete']);

        // 3. A table without versioning cannot be edited in a workspace (without live_edit),
        //    for both non-admin editors and admins, while remaining editable in LIVE.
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

        // 4. ListSortingViewFactory::buildBulkEditHeader() enforces the same
        //    workspace live-edit and readOnly table rules even for admins.
        $sortingFactory = $this->get(ListSortingViewFactory::class);
        $request = $this->createListRequest(self::STORAGE, ['displayMode' => 'compact', 'table' => self::PLAIN_TABLE]);
        $columns = [['field' => 'title', 'label' => 'Title', 'type' => 'input', 'isLabelField' => true]];
        self::assertNull(
            $sortingFactory->buildBulkEditHeader(
                self::PLAIN_TABLE,
                $columns,
                self::STORAGE,
                'compact',
                $request,
                true,
            ),
            'Non-versioned table must not offer bulk edit in a workspace even for an admin.',
        );

        $this->switchWorkspace(0);
        self::assertNotNull(
            $sortingFactory->buildBulkEditHeader(
                self::PLAIN_TABLE,
                $columns,
                self::STORAGE,
                'compact',
                $request,
                true,
            ),
            'Non-versioned table offers bulk edit in live workspace.',
        );

        $originalTca = $GLOBALS['TCA'];
        $GLOBALS['TCA'][self::PLAIN_TABLE]['ctrl']['readOnly'] = true;
        $this->get(TcaSchemaFactory::class)->rebuild($GLOBALS['TCA']);
        try {
            self::assertNull(
                $sortingFactory->buildBulkEditHeader(
                    self::PLAIN_TABLE,
                    $columns,
                    self::STORAGE,
                    'compact',
                    $request,
                    true,
                ),
                'Read-only table must not offer bulk edit even for an admin.',
            );
        } finally {
            $GLOBALS['TCA'] = $originalTca;
            $this->get(TcaSchemaFactory::class)->rebuild($originalTca);
        }
    }
}
