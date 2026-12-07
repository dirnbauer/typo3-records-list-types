<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Tests\Unit\Service\Canvas;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Localization\LanguageService;
use TYPO3\CMS\Core\Schema\Field\CategoryFieldType;
use TYPO3\CMS\Core\Schema\Field\FieldCollection;
use TYPO3\CMS\Core\Schema\Field\GroupFieldType;
use TYPO3\CMS\Core\Schema\Field\InputFieldType;
use TYPO3\CMS\Core\Schema\Field\LanguageFieldType;
use TYPO3\CMS\Core\Schema\Field\NumberFieldType;
use TYPO3\CMS\Core\Schema\Field\SelectRelationFieldType;
use TYPO3\CMS\Core\Schema\TcaSchema;
use TYPO3\CMS\Core\Schema\TcaSchemaFactory;
use Webconsulting\RecordsListTypes\Service\Canvas\RecordRelationGraphService;
use Webconsulting\RecordsListTypes\Service\RecordFieldPermissionService;
use Webconsulting\RecordsListTypes\Service\RecordSortingService;
use Webconsulting\RecordsListTypes\Service\TcaTableConfigurationService;

final class RecordRelationGraphServiceTest extends TestCase
{
    private ?LanguageService $previousLang = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousLang = ($GLOBALS['LANG'] ?? null) instanceof LanguageService ? $GLOBALS['LANG'] : null;

        $lang = self::createStub(LanguageService::class);
        $lang->method('sL')->willReturnCallback(
            static fn(string $input): string => match ($input) {
                'core.core:labels.no_title' => '[No title]',
                default => $input,
            },
        );
        $lang->method('translate')->willReturnCallback(
            static function (string $id, string $domain, array $arguments = []): string {
                if ($id === 'relation.usedBy' && $domain === 'records_list_types.messages') {
                    return 'Used by ' . (string)($arguments['table'] ?? '');
                }

                return '';
            },
        );
        $GLOBALS['LANG'] = $lang;
    }

    protected function tearDown(): void
    {
        if ($this->previousLang instanceof LanguageService) {
            $GLOBALS['LANG'] = $this->previousLang;
        } else {
            unset($GLOBALS['LANG']);
        }
        parent::tearDown();
    }

    #[Test]
    public function normalAndParentRelationsProduceLinksCountsAndGroupedRelatedText(): void
    {
        $subject = $this->createSubject([
            'tt_content' => $this->createContentSchema(),
            'sys_category' => $this->createCategorySchema(),
        ]);

        $zones = [
            $this->zone('tt_content', 'Page Content', [
                $this->card('tt_content', 10, 'Overview'),
                $this->card('tt_content', 11, ''),
            ]),
            $this->zone('sys_category', 'Category', [
                $this->card('sys_category', 1, 'Sports'),
                $this->card('sys_category', 2, 'Local'),
            ]),
        ];

        $refIndexRows = [
            $this->refRow('tt_content', 10, 'records', 'tt_content', 11),
            $this->refRow('sys_category', 2, 'parent', 'sys_category', 1),
        ];

        $graph = $subject->resolveGraphFromRows($zones, $refIndexRows, [], $this->createAdminUser(), 0);

        self::assertSame([
            ['tt_content:10', 'tt_content:11', 'Items'],
            ['sys_category:2', 'sys_category:1', 'Parent'],
        ], $graph['links']);

        self::assertSame([
            'tt_content:10' => 1,
            'tt_content:11' => 1,
            'sys_category:1' => 1,
            'sys_category:2' => 1,
        ], $graph['relationCountByCard']);

        self::assertSame([
            ['label' => 'Items', 'titles' => ['[No title]']],
        ], $graph['relatedByCard']['tt_content:10']);
        self::assertSame([
            ['label' => 'Used by Page Content', 'titles' => ['Overview']],
        ], $graph['relatedByCard']['tt_content:11']);
        self::assertSame([
            ['label' => 'Used by Category', 'titles' => ['Local']],
        ], $graph['relatedByCard']['sys_category:1']);
        self::assertSame([
            ['label' => 'Parent', 'titles' => ['Sports']],
        ], $graph['relatedByCard']['sys_category:2']);
    }

    #[Test]
    public function oppositeSideMmRelationTurnsAroundUsingRefFieldAndLeavesAmbiguousRowsOut(): void
    {
        $subject = $this->createSubject([
            'sys_category' => $this->createCategorySchema(),
            'tt_content' => $this->createContentSchema(),
            'tx_dual' => new TcaSchema(
                'tx_dual',
                new FieldCollection([
                    'primary_categories' => new CategoryFieldType('primary_categories', [
                        'label' => 'Primary categories',
                        'foreign_table' => 'sys_category',
                        'MM' => 'sys_category_record_mm',
                        'MM_opposite_field' => 'items',
                    ], []),
                    'secondary_categories' => new CategoryFieldType('secondary_categories', [
                        'label' => 'Secondary categories',
                        'foreign_table' => 'sys_category',
                        'MM' => 'sys_category_record_mm',
                        'MM_opposite_field' => 'items',
                    ], []),
                    'tags' => new SelectRelationFieldType('tags', [
                        'label' => 'Tags',
                        'foreign_table' => 'tx_tag',
                        'MM' => 'tx_dual_tag_mm',
                    ], []),
                ]),
                [],
            ),
            'tx_tag' => new TcaSchema('tx_tag', new FieldCollection([]), []),
        ]);

        $zones = [
            $this->zone('tt_content', 'Page Content', [
                $this->card('tt_content', 10, 'Article'),
            ]),
            $this->zone('tx_dual', 'Dual', [
                $this->card('tx_dual', 20, 'Dual Item'),
            ]),
            $this->zone('sys_category', 'Category', [
                $this->card('sys_category', 1, 'Sports'),
                $this->card('sys_category', 2, 'Local'),
            ]),
            $this->zone('tx_tag', 'Tag', [
                $this->card('tx_tag', 30, 'Featured'),
            ]),
        ];

        $refIndexRows = [
            // Single candidate on tt_content with explicit ref_field
            $this->refRow('sys_category', 1, 'items', 'tt_content', 10, refField: 'categories'),
            // Single candidate on tt_content with empty ref_field -> still resolves
            $this->refRow('sys_category', 2, 'items', 'tt_content', 10, refField: ''),
            // Two candidates on tx_dual with explicit ref_field -> resolves to secondary_categories
            $this->refRow('sys_category', 1, 'items', 'tx_dual', 20, refField: 'secondary_categories'),
            // Two candidates on tx_dual with empty ref_field -> ambiguous, left out
            $this->refRow('sys_category', 2, 'items', 'tx_dual', 20, refField: ''),
            // Local-side MM without MM_opposite_field -> keeps stored direction
            $this->refRow('tx_dual', 20, 'tags', 'tx_tag', 30),
        ];

        $graph = $subject->resolveGraphFromRows($zones, $refIndexRows, [], $this->createAdminUser(), 0);

        self::assertSame([
            ['tt_content:10', 'sys_category:1', 'Categories'],
            ['tt_content:10', 'sys_category:2', 'Categories'],
            ['tx_dual:20', 'sys_category:1', 'Secondary categories'],
            ['tx_dual:20', 'tx_tag:30', 'Tags'],
        ], $graph['links']);

        self::assertSame([
            ['label' => 'Categories', 'titles' => ['Sports', 'Local']],
        ], $graph['relatedByCard']['tt_content:10']);
        self::assertSame([
            ['label' => 'Used by Page Content', 'titles' => ['Article']],
            ['label' => 'Used by Dual', 'titles' => ['Dual Item']],
        ], $graph['relatedByCard']['sys_category:1']);
        self::assertSame(2, $graph['relationCountByCard']['sys_category:1']);
        self::assertSame(1, $graph['relationCountByCard']['sys_category:2']);
    }

    #[Test]
    public function deduplicatesPerPairAndFieldAndCountsDistinctNeighborsOnceAcrossDirections(): void
    {
        $subject = $this->createSubject([
            'tt_content' => $this->createContentSchema(),
        ]);

        $zones = [
            $this->zone('tt_content', 'Page Content', [
                $this->card('tt_content', 1, 'Alpha'),
                $this->card('tt_content', 2, 'Beta'),
            ]),
        ];

        $refIndexRows = [
            // Duplicate (1 -> 2, records)
            $this->refRow('tt_content', 1, 'records', 'tt_content', 2),
            $this->refRow('tt_content', 1, 'records', 'tt_content', 2),
            // Different field on same pair (1 -> 2, related)
            $this->refRow('tt_content', 1, 'related', 'tt_content', 2),
            // Reverse direction (2 -> 1, records)
            $this->refRow('tt_content', 2, 'records', 'tt_content', 1),
            // Self-loop (1 -> 1, records) must be omitted
            $this->refRow('tt_content', 1, 'records', 'tt_content', 1),
        ];

        $graph = $subject->resolveGraphFromRows($zones, $refIndexRows, [], $this->createAdminUser(), 0);

        self::assertSame([
            ['tt_content:1', 'tt_content:2', 'Items'],
            ['tt_content:1', 'tt_content:2', 'Related'],
            ['tt_content:2', 'tt_content:1', 'Items'],
        ], $graph['links']);

        self::assertSame(1, $graph['relationCountByCard']['tt_content:1']);
        self::assertSame(1, $graph['relationCountByCard']['tt_content:2']);

        self::assertSame([
            ['label' => 'Items', 'titles' => ['Beta']],
            ['label' => 'Related', 'titles' => ['Beta']],
            ['label' => 'Used by Page Content', 'titles' => ['Beta']],
        ], $graph['relatedByCard']['tt_content:1']);
        self::assertSame([
            ['label' => 'Items', 'titles' => ['Alpha']],
            ['label' => 'Used by Page Content', 'titles' => ['Alpha']],
        ], $graph['relatedByCard']['tt_content:2']);
    }

    #[Test]
    public function excludesTranslationPointersOriginPointersSoftRefsStringRowsAndOffCanvasTargets(): void
    {
        $subject = $this->createSubject([
            'tt_content' => $this->createContentSchema(),
        ]);

        $zones = [
            $this->zone('tt_content', 'Page Content', [
                $this->card('tt_content', 1, 'Alpha'),
                $this->card('tt_content', 2, 'Beta'),
            ]),
        ];

        $refIndexRows = [
            $this->refRow('tt_content', 2, 'l10n_parent', 'tt_content', 1),
            $this->refRow('tt_content', 2, 'l10n_source', 'tt_content', 1),
            $this->refRow('tt_content', 2, 't3_origuid', 'tt_content', 1),
            $this->refRow('tt_content', 1, 'records', 'tt_content', 2, softrefKey: 'typolink'),
            $this->refRow('tt_content', 1, 'records', '_STRING', 0),
            $this->refRow('tt_content', 1, 'records', 'tt_content', -2),
            $this->refRow('tt_content', 1, 'records', 'tt_content', 999),
        ];

        $graph = $subject->resolveGraphFromRows($zones, $refIndexRows, [], $this->createAdminUser(), 0);

        self::assertSame([], $graph['links']);
        self::assertSame(0, $graph['relationCountByCard']['tt_content:1']);
        self::assertSame(0, $graph['relationCountByCard']['tt_content:2']);
    }

    #[Test]
    public function connectedTranslationsMapBothSourceAndTargetRelationsToTheirParentCard(): void
    {
        $subject = $this->createSubject([
            'tt_content' => $this->createContentSchema(),
            'sys_category' => $this->createCategorySchema(),
        ]);

        $cardWithTranslation = $this->card('tt_content', 10, 'English Parent');
        $cardWithTranslation['translations'] = [
            [
                'state' => 'translated',
                'uid' => 11,
                'rawRecord' => ['uid' => 11, 't3ver_oid' => 0, 't3ver_wsid' => 0],
            ],
            [
                'state' => 'untranslated',
                'languageId' => 2,
                'parentUid' => 10,
            ],
        ];

        $zones = [
            $this->zone('tt_content', 'Page Content', [
                $cardWithTranslation,
                $this->card('tt_content', 20, 'Other Element'),
            ]),
            $this->zone('sys_category', 'Category', [
                $this->card('sys_category', 1, 'Shared Category'),
                $this->card('sys_category', 2, 'German Only Category'),
            ]),
        ];

        $refIndexRows = [
            // Both parent (10) and translation (11) have category 1 -> deduplicated
            $this->refRow('sys_category', 1, 'items', 'tt_content', 10, refField: 'categories'),
            $this->refRow('sys_category', 1, 'items', 'tt_content', 11, refField: 'categories'),
            // Only translation (11) has category 2 -> reported on parent card tt_content:10
            $this->refRow('sys_category', 2, 'items', 'tt_content', 11, refField: 'categories'),
            // Another card points directly to translation 11 -> target mapped to parent tt_content:10
            $this->refRow('tt_content', 20, 'records', 'tt_content', 11),
            // Translation points to its own parent -> excluded both as l10n_parent and self-loop
            $this->refRow('tt_content', 11, 'l10n_parent', 'tt_content', 10),
        ];

        $graph = $subject->resolveGraphFromRows($zones, $refIndexRows, [], $this->createAdminUser(), 0);

        self::assertSame([
            ['tt_content:10', 'sys_category:1', 'Categories'],
            ['tt_content:10', 'sys_category:2', 'Categories'],
            ['tt_content:20', 'tt_content:10', 'Items'],
        ], $graph['links']);

        self::assertSame(3, $graph['relationCountByCard']['tt_content:10']);
        self::assertSame([
            ['label' => 'Categories', 'titles' => ['Shared Category', 'German Only Category']],
            ['label' => 'Used by Page Content', 'titles' => ['Other Element']],
        ], $graph['relatedByCard']['tt_content:10']);
    }

    #[Test]
    public function workspacePrecedenceDecidesPerRecordAndFieldBeforeCheckingCanvasTargets(): void
    {
        $subject = $this->createSubject([
            'tt_content' => $this->createContentSchema(),
            'sys_category' => $this->createCategorySchema(),
        ]);

        // In workspace 1:
        // - tt_content:10 has a modified version (uid 110) whose `records` was cleared in WS
        // - tt_content:20 is an unversioned live record; its `records` has a WS row pointing
        //   off-canvas (999), which MUST shadow its live row (pointing to 10); meanwhile its
        //   `related` field has no WS row and falls back to live (pointing to 30).
        // - tt_content:30 is a move pointer (uid 130, t3ver_oid 30) referenced via workspace uid 130.
        // - sys_category:1 is unchanged; sys_refindex still carries stale live link to tt_content:10,
        //   which MUST be ignored in WS=1 in favor of direct MM relations.
        $zones = [
            $this->zone('tt_content', 'Page Content', [
                $this->card('tt_content', 10, 'Modified Cleared', [
                    'uid' => 10,
                    '_ORIG_uid' => 110,
                    't3ver_oid' => 10,
                    't3ver_wsid' => 1,
                    't3ver_state' => 0,
                ]),
                $this->card('tt_content', 20, 'Unchanged Live'),
                $this->card('tt_content', 30, 'Moved Target', [
                    'uid' => 130,
                    't3ver_oid' => 30,
                    't3ver_wsid' => 1,
                    't3ver_state' => 4,
                ]),
            ]),
            $this->zone('sys_category', 'Category', [
                $this->card('sys_category', 1, 'Sports'),
            ]),
        ];

        $refIndexRows = [
            // Live row for modified record 10 (must NOT be used; version 110 has no rows)
            $this->refRow('tt_content', 10, 'records', 'tt_content', 20, workspace: 0),
            // Live row for unversioned record 20 in `records` (shadowed by WS row pointing off-canvas!)
            $this->refRow('tt_content', 20, 'records', 'tt_content', 10, workspace: 0),
            $this->refRow('tt_content', 20, 'records', 'tt_content', 999, workspace: 1),
            // Live row for unversioned record 20 in `related` (no WS row -> falls back to live; matches move pointer via ws uid 130)
            $this->refRow('tt_content', 20, 'related', 'tt_content', 130, workspace: 0),
            // Stale turned-around category row in sys_refindex (must be ignored in workspace 1)
            $this->refRow('sys_category', 1, 'items', 'tt_content', 10, workspace: 0, refField: 'categories'),
        ];

        // Direct MM query returns only the workspace-valid category assignment for moved record (shownRowUid 130)
        $mmRelations = [
            ['fromTable' => 'tt_content', 'fromUid' => 130, 'fromField' => 'categories', 'toTable' => 'sys_category', 'toUid' => 1],
            // Stale live row for modified record 10 must not match shownRowCardByTableAndUid (which holds 110)
            ['fromTable' => 'tt_content', 'fromUid' => 10, 'fromField' => 'categories', 'toTable' => 'sys_category', 'toUid' => 1],
        ];

        $graph = $subject->resolveGraphFromRows($zones, $refIndexRows, $mmRelations, $this->createAdminUser(), 1);

        self::assertSame([
            ['tt_content:20', 'tt_content:30', 'Related'],
            ['tt_content:30', 'sys_category:1', 'Categories'],
        ], $graph['links']);

        // Same scenario when SQL target filtering omits the off-canvas workspace row (999)
        // and reports `(tt_content, 20, records)` via $workspaceOverriddenFields instead.
        $targetFilteredRefIndexRows = array_values(array_filter(
            $refIndexRows,
            static fn(array $row): bool => (int)$row['ref_uid'] !== 999,
        ));
        $filteredGraph = $subject->resolveGraphFromRows(
            $zones,
            $targetFilteredRefIndexRows,
            $mmRelations,
            $this->createAdminUser(),
            1,
            ["tt_content\0" . "20\0records" => true],
        );

        self::assertSame([
            ['tt_content:20', 'tt_content:30', 'Related'],
            ['tt_content:30', 'sys_category:1', 'Categories'],
        ], $filteredGraph['links']);
    }

    #[Test]
    public function respectsExcludeFieldPermissionsForEditorsAndGrantsAllToAdmins(): void
    {
        $subject = $this->createSubject([
            'tt_content' => $this->createContentSchema(),
            'sys_category' => $this->createCategorySchema(),
        ]);

        $zones = [
            $this->zone('tt_content', 'Page Content', [
                $this->card('tt_content', 10, 'Alpha'),
                $this->card('tt_content', 11, 'Beta'),
            ]),
            $this->zone('sys_category', 'Category', [
                $this->card('sys_category', 1, 'Sports'),
            ]),
        ];

        $refIndexRows = [
            // `records` is NOT an exclude field
            $this->refRow('tt_content', 10, 'records', 'tt_content', 11),
            // `related` IS an exclude field
            $this->refRow('tt_content', 10, 'related', 'tt_content', 11),
            // `categories` IS an exclude field (turned around from sys_category.items)
            $this->refRow('sys_category', 1, 'items', 'tt_content', 10, refField: 'categories'),
        ];

        $restrictedEditor = $this->createEditorUser(['tt_content', 'sys_category'], []);
        $restrictedGraph = $subject->resolveGraphFromRows($zones, $refIndexRows, [], $restrictedEditor, 0);
        self::assertSame([
            ['tt_content:10', 'tt_content:11', 'Items'],
        ], $restrictedGraph['links']);

        $editorWithCategories = $this->createEditorUser(['tt_content', 'sys_category'], ['tt_content:categories']);
        $categoriesGraph = $subject->resolveGraphFromRows($zones, $refIndexRows, [], $editorWithCategories, 0);
        self::assertSame([
            ['tt_content:10', 'sys_category:1', 'Categories'],
            ['tt_content:10', 'tt_content:11', 'Items'],
        ], $categoriesGraph['links']);

        $adminGraph = $subject->resolveGraphFromRows($zones, $refIndexRows, [], $this->createAdminUser(), 0);
        self::assertSame([
            ['tt_content:10', 'sys_category:1', 'Categories'],
            ['tt_content:10', 'tt_content:11', 'Items'],
            ['tt_content:10', 'tt_content:11', 'Related'],
        ], $adminGraph['links']);

        $noUserGraph = $subject->resolveGraphFromRows($zones, $refIndexRows, [], null, 0);
        self::assertSame([], $noUserGraph['links']);
    }

    #[Test]
    public function dropsStaleReferenceIndexRowsForRemovedSourceAndOppositeFields(): void
    {
        $subject = $this->createSubject([
            'tt_content' => $this->createContentSchema(),
            'sys_category' => $this->createCategorySchema(),
            'tx_plain' => new TcaSchema(
                'tx_plain',
                new FieldCollection([
                    'title' => new InputFieldType('title', ['label' => 'Title']),
                    'tags' => new SelectRelationFieldType('tags', [
                        'label' => 'Tags',
                        'foreign_table' => 'tx_tag',
                        'MM' => 'tx_plain_tag_mm',
                        'MM_match_fields' => ['fieldname' => 'tags'],
                    ], []),
                ]),
                [],
            ),
            'tx_tag' => new TcaSchema('tx_tag', new FieldCollection([]), []),
        ]);

        $zones = [
            $this->zone('tt_content', 'Page Content', [
                $this->card('tt_content', 10, 'Alpha'),
                $this->card('tt_content', 11, 'Beta'),
            ]),
            $this->zone('sys_category', 'Category', [
                $this->card('sys_category', 1, 'Sports'),
            ]),
            $this->zone('tx_plain', 'Plain', [
                $this->card('tx_plain', 20, 'Plain Item'),
            ]),
            $this->zone('tx_tag', 'Tag', [
                $this->card('tx_tag', 30, 'Tag Item'),
            ]),
        ];

        $refIndexRows = [
            // Stale direct row: field no longer exists in tt_content TCA
            $this->refRow('tt_content', 10, 'removed_secret_field', 'tt_content', 11),
            // Stale turned-around MM row: ref_field no longer exists on tt_content (which still has `categories`)
            $this->refRow('sys_category', 1, 'items', 'tt_content', 10, refField: 'removed_categories'),
            // Stale turned-around MM row: ref_field no longer exists on tx_plain (which has no opposite MM fields left)
            $this->refRow('sys_category', 1, 'items', 'tx_plain', 20, refField: 'removed_categories'),
            // Valid direct row
            $this->refRow('tt_content', 10, 'records', 'tt_content', 11),
            // Valid local-side MM row whose own MM_match_fields['fieldname'] matches ref_field
            $this->refRow('tx_plain', 20, 'tags', 'tx_tag', 30, refField: 'tags'),
        ];

        $restrictedEditor = $this->createEditorUser(['tt_content', 'sys_category', 'tx_plain', 'tx_tag'], []);
        $editorGraph = $subject->resolveGraphFromRows($zones, $refIndexRows, [], $restrictedEditor, 0);
        self::assertSame([
            ['tt_content:10', 'tt_content:11', 'Items'],
            ['tx_plain:20', 'tx_tag:30', 'Tags'],
        ], $editorGraph['links']);

        $adminGraph = $subject->resolveGraphFromRows($zones, $refIndexRows, [], $this->createAdminUser(), 0);
        self::assertSame([
            ['tt_content:10', 'tt_content:11', 'Items'],
            ['tx_plain:20', 'tx_tag:30', 'Tags'],
        ], $adminGraph['links']);
    }

    #[Test]
    public function applyGraphToZonesUpdatesRecordsWithoutMutatingOriginalTableEntry(): void
    {
        $subject = $this->createSubject([]);

        $originalTable = [
            'tableName' => 'tt_content',
            'records' => [['uid' => 10, 'title' => 'Alpha']],
        ];
        $zones = [
            [
                'id' => 'tt_content',
                'tableName' => 'tt_content',
                'title' => 'Page Content',
                'table' => $originalTable,
                'records' => [
                    $this->card('tt_content', 10, 'Alpha'),
                    $this->card('tt_content', 11, 'Beta'),
                ],
            ],
        ];

        $updated = $subject->applyGraphToZones($zones, [
            'links' => [['tt_content:10', 'tt_content:11', 'Items']],
            'relationCountByCard' => ['tt_content:10' => 1],
            'relatedByCard' => [
                'tt_content:10' => [['label' => 'Items', 'titles' => ['Beta']]],
            ],
        ]);

        self::assertSame($originalTable, $updated[0]['table']);
        /** @var list<array<string, mixed>> $records */
        $records = $updated[0]['records'];
        self::assertSame(1, $records[0]['relationCount']);
        self::assertSame([['label' => 'Items', 'titles' => ['Beta']]], $records[0]['related']);
        self::assertSame(0, $records[1]['relationCount']);
        self::assertSame([], $records[1]['related']);
    }

    /**
     * @param array<string, TcaSchema> $schemata
     */
    private function createSubject(array $schemata): RecordRelationGraphService
    {
        $tcaSchemaFactory = self::createStub(TcaSchemaFactory::class);
        $tcaSchemaFactory->method('has')->willReturnCallback(
            static fn(string $name): bool => isset($schemata[$name]),
        );
        $tcaSchemaFactory->method('get')->willReturnCallback(
            static fn(string $name): TcaSchema => $schemata[$name],
        );

        $tcaConfigService = new TcaTableConfigurationService();

        return new RecordRelationGraphService(
            self::createStub(ConnectionPool::class),
            new Context(),
            $tcaSchemaFactory,
            $tcaConfigService,
            new RecordSortingService(),
            new RecordFieldPermissionService($tcaSchemaFactory, $tcaConfigService),
        );
    }

    private function createContentSchema(): TcaSchema
    {
        return new TcaSchema(
            'tt_content',
            new FieldCollection([
                'sys_language_uid' => new LanguageFieldType('sys_language_uid', []),
                'l10n_parent' => new SelectRelationFieldType('l10n_parent', ['foreign_table' => 'tt_content'], []),
                'l10n_source' => new InputFieldType('l10n_source', []),
                't3_origuid' => new NumberFieldType('t3_origuid', []),
                'records' => new GroupFieldType('records', [
                    'label' => 'Items',
                    'allowed' => 'tt_content',
                    'exclude' => false,
                ], []),
                'related' => new GroupFieldType('related', [
                    'label' => 'Related:',
                    'allowed' => 'tt_content',
                    'exclude' => true,
                ], []),
                'categories' => new CategoryFieldType('categories', [
                    'label' => 'Categories',
                    'exclude' => true,
                    'foreign_table' => 'sys_category',
                    'MM' => 'sys_category_record_mm',
                    'MM_opposite_field' => 'items',
                ], []),
            ]),
            [
                'languageField' => 'sys_language_uid',
                'transOrigPointerField' => 'l10n_parent',
                'translationSource' => 'l10n_source',
                'origUid' => 't3_origuid',
            ],
        );
    }

    private function createCategorySchema(): TcaSchema
    {
        return new TcaSchema(
            'sys_category',
            new FieldCollection([
                'parent' => new CategoryFieldType('parent', [
                    'label' => 'Parent',
                    'foreign_table' => 'sys_category',
                    'relationship' => 'oneToOne',
                ], []),
                'items' => new GroupFieldType('items', [
                    'label' => 'Items',
                    'allowed' => '*',
                    'MM' => 'sys_category_record_mm',
                ], []),
            ]),
            [],
        );
    }

    private function createAdminUser(): BackendUserAuthentication
    {
        $user = self::createStub(BackendUserAuthentication::class);
        $user->method('isAdmin')->willReturn(true);

        return $user;
    }

    /**
     * @param list<string> $tablesSelect
     * @param list<string> $nonExcludeFields
     */
    private function createEditorUser(array $tablesSelect, array $nonExcludeFields): BackendUserAuthentication
    {
        $user = self::createStub(BackendUserAuthentication::class);
        $user->method('isAdmin')->willReturn(false);
        $user->method('check')->willReturnCallback(
            static fn(string $type, string $value): bool => match ($type) {
                'tables_select' => in_array($value, $tablesSelect, true),
                'non_exclude_fields' => in_array($value, $nonExcludeFields, true),
                default => false,
            },
        );

        return $user;
    }

    /**
     * @param list<array<string, mixed>> $records
     * @return array<string, mixed>
     */
    private function zone(string $tableName, string $title, array $records): array
    {
        return [
            'id' => $tableName,
            'tableName' => $tableName,
            'title' => $title,
            'records' => $records,
        ];
    }

    /**
     * @param array<string, mixed>|null $rawRecord
     * @return array<string, mixed>
     */
    private function card(string $tableName, int $liveUid, string $title, ?array $rawRecord = null): array
    {
        $raw = $rawRecord ?? ['uid' => $liveUid, 't3ver_oid' => 0, 't3ver_wsid' => 0, 't3ver_state' => 0];

        return [
            'uid' => $raw['uid'] ?? $liveUid,
            'cardId' => $tableName . ':' . $liveUid,
            'title' => $title,
            'rawRecord' => $raw,
            'relationCount' => 0,
            'related' => [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function refRow(
        string $table,
        int $recuid,
        string $field,
        string $refTable,
        int $refUid,
        int $workspace = 0,
        string $refField = '',
        string $softrefKey = '',
    ): array {
        return [
            'tablename' => $table,
            'recuid' => $recuid,
            'field' => $field,
            'workspace' => $workspace,
            'ref_table' => $refTable,
            'ref_uid' => $refUid,
            'ref_field' => $refField,
            'softref_key' => $softrefKey,
        ];
    }
}
