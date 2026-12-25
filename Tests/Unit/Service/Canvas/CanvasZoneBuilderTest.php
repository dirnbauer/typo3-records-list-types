<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Tests\Unit\Service\Canvas;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\DateTimeAspect;
use TYPO3\CMS\Core\Schema\Field\CheckboxFieldType;
use TYPO3\CMS\Core\Schema\Field\DateTimeFieldType;
use TYPO3\CMS\Core\Schema\Field\FieldCollection;
use TYPO3\CMS\Core\Schema\Field\TextFieldType;
use TYPO3\CMS\Core\Schema\TcaSchema;
use TYPO3\CMS\Core\Schema\TcaSchemaFactory;
use Webconsulting\RecordsListTypes\Service\Canvas\CanvasZoneBuilder;
use Webconsulting\RecordsListTypes\Service\RecordFieldPermissionService;
use Webconsulting\RecordsListTypes\Service\RecordSortingService;
use Webconsulting\RecordsListTypes\Service\TcaTableConfigurationService;

final class CanvasZoneBuilderTest extends TestCase
{
    private const int NOW = 1_780_000_000;

    /**
     * @param array<string, mixed> $rawRecord
     */
    #[Test]
    #[DataProvider('recordStateProvider')]
    public function buildZoneComputesStateAndStateWhenShown(
        array $rawRecord,
        string $expectedState,
        string $expectedStateWhenShown,
    ): void {
        $admin = self::createStub(BackendUserAuthentication::class);
        $admin->method('isAdmin')->willReturn(true);
        $GLOBALS['BE_USER'] = $admin;

        $subject = $this->createSubject([
            'tt_content' => $this->createSchema('tt_content', 'hidden', 'starttime', 'endtime'),
        ]);

        $zone = $subject->buildZone([
            'tableName' => 'tt_content',
            'records' => [['uid' => 1, 'rawRecord' => $rawRecord]],
        ], false, false);

        self::assertSame($expectedState, $zone['records'][0]['state']);
        self::assertSame($expectedStateWhenShown, $zone['records'][0]['stateWhenShown']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, string}>
     */
    public static function recordStateProvider(): iterable
    {
        yield 'plain visible record' => [
            ['hidden' => 0, 'starttime' => 0, 'endtime' => 0],
            'visible',
            'visible',
        ];
        yield 'active time window' => [
            ['hidden' => 0, 'starttime' => self::NOW - 60, 'endtime' => self::NOW + 60],
            'visible',
            'visible',
        ];
        yield 'starttime equal to now is visible' => [
            ['hidden' => 0, 'starttime' => self::NOW, 'endtime' => 0],
            'visible',
            'visible',
        ];
        yield 'future starttime is scheduled' => [
            ['hidden' => 0, 'starttime' => self::NOW + 3600, 'endtime' => 0],
            'scheduled',
            'scheduled',
        ];
        yield 'past endtime is expired' => [
            ['hidden' => 0, 'starttime' => 0, 'endtime' => self::NOW - 3600],
            'expired',
            'expired',
        ];
        yield 'endtime equal to now is expired' => [
            ['hidden' => 0, 'starttime' => 0, 'endtime' => self::NOW],
            'expired',
            'expired',
        ];
        yield 'future starttime takes precedence over past endtime' => [
            ['hidden' => 0, 'starttime' => self::NOW + 60, 'endtime' => self::NOW - 60],
            'scheduled',
            'scheduled',
        ];
        yield 'hidden record without time window becomes visible when shown' => [
            ['hidden' => 1, 'starttime' => 0, 'endtime' => 0],
            'hidden',
            'visible',
        ];
        yield 'hidden record with future starttime becomes scheduled when shown' => [
            ['hidden' => 1, 'starttime' => self::NOW + 3600, 'endtime' => 0],
            'hidden',
            'scheduled',
        ];
        yield 'hidden record with past endtime becomes expired when shown' => [
            ['hidden' => 1, 'starttime' => 0, 'endtime' => self::NOW - 3600],
            'hidden',
            'expired',
        ];
        yield 'string timestamps are parsed' => [
            ['hidden' => '0', 'starttime' => (string)(self::NOW + 120), 'endtime' => '0'],
            'scheduled',
            'scheduled',
        ];
        yield 'iso datetime string in future is scheduled' => [
            ['hidden' => 0, 'starttime' => gmdate('Y-m-d H:i:s', self::NOW + 3600), 'endtime' => '0000-00-00 00:00:00'],
            'scheduled',
            'scheduled',
        ];
    }

    #[Test]
    public function buildZoneReadsCustomDisabledFieldFromSchemaCapabilities(): void
    {
        $subject = $this->createSubject([
            'fe_users' => $this->createSchema('fe_users', 'disable', 'starttime', 'endtime'),
            'plain_table' => $this->createSchema('plain_table', null, null, null),
        ]);

        $feUsersRecord = $subject->buildZone([
            'tableName' => 'fe_users',
            'records' => [['uid' => 1, 'rawRecord' => ['disable' => 1]]],
        ], false, false)['records'][0];
        self::assertSame('hidden', $feUsersRecord['state']);
        self::assertSame('visible', $feUsersRecord['stateWhenShown']);

        $plainRecord = $subject->buildZone([
            'tableName' => 'plain_table',
            'records' => [['uid' => 1, 'rawRecord' => ['hidden' => 1, 'starttime' => self::NOW + 999]]],
        ], false, false)['records'][0];
        self::assertSame('visible', $plainRecord['state']);
        self::assertSame('visible', $plainRecord['stateWhenShown']);

        $unknownRecord = $subject->buildZone([
            'tableName' => 'unknown_table',
            'records' => [['uid' => 1, 'rawRecord' => ['hidden' => 1]]],
        ], false, false)['records'][0];
        self::assertSame('visible', $unknownRecord['state']);
        self::assertSame('visible', $unknownRecord['stateWhenShown']);
    }

    #[Test]
    public function buildStateSummaryCountsEveryStateAndWorkspaceFlagIndependently(): void
    {
        $subject = $this->createSubject([]);

        $summary = $subject->buildStateSummary([
            ['state' => 'visible', 'workspaceState' => null],
            ['state' => 'visible', 'workspaceState' => 'changed'],
            ['state' => 'hidden', 'workspaceState' => 'new'],
            ['state' => 'scheduled', 'workspaceState' => null],
            ['state' => 'expired', 'workspaceState' => 'move'],
            ['state' => 'hidden', 'workspaceState' => 'deleted'],
        ]);

        self::assertSame([
            'visible' => 2,
            'hidden' => 2,
            'scheduled' => 1,
            'expired' => 1,
            'workspace' => 4,
        ], $summary);
    }

    #[Test]
    public function buildZoneEnrichesRecordsComputesCountsAndLeavesTableEntryUnchanged(): void
    {
        $admin = self::createStub(BackendUserAuthentication::class);
        $admin->method('isAdmin')->willReturn(true);
        $GLOBALS['BE_USER'] = $admin;

        $subject = $this->createSubject([
            'tt_content' => $this->createSchema('tt_content', 'hidden', 'starttime', 'endtime'),
        ]);

        $originalTableEntry = [
            'tableName' => 'tt_content',
            'tableLabel' => 'Page Content',
            'recordCount' => 5,
            'singleTableUrl' => '/typo3/module/content/records?id=10&table=tt_content&displayMode=canvas',
            'filters' => [
                'visible' => false,
                'items' => [['id' => 'title', 'type' => 'text']],
            ],
            'records' => [
                [
                    'uid' => 10,
                    'title' => 'Hero Banner',
                    'workspaceState' => null,
                    'displayValues' => [
                        'header' => ['formatted' => '<strong>Hero</strong> Banner'],
                        'bodytext' => ['formatted' => '<p>Über Uns</p>'],
                    ],
                    'rawRecord' => ['uid' => 10, 't3ver_oid' => 0, 'hidden' => 0, 'starttime' => 0, 'endtime' => 0],
                ],
                [
                    'uid' => 42,
                    'title' => 'Draft Move',
                    'workspaceState' => 'move',
                    'displayValues' => [],
                    'rawRecord' => ['uid' => 42, 't3ver_oid' => 12, 'hidden' => 1, 'starttime' => self::NOW + 600, 'endtime' => 0],
                ],
            ],
        ];

        $zone = $subject->buildZone(
            $originalTableEntry,
            isSingleTable: false,
            disableSingleTableView: false,
            filterUrl: '/typo3/module/content/records?id=10&table=tt_content&displayMode=canvas&filters=1',
            activeFilterCount: 2,
        );

        self::assertSame('tt_content', $zone['id']);
        self::assertSame('tt_content', $zone['tableName']);
        self::assertSame('Page Content', $zone['title']);
        self::assertSame($originalTableEntry, $zone['table']);
        self::assertArrayNotHasKey('cardId', $zone['table']['records'][0]);
        self::assertArrayNotHasKey('activeCount', $zone['table']['filters']);

        self::assertSame(2, $zone['shownCount']);
        self::assertSame(5, $zone['totalCount']);
        self::assertTrue($zone['hasMore']);
        self::assertSame(3, $zone['moreCount']);
        self::assertSame('/typo3/module/content/records?id=10&table=tt_content&displayMode=canvas', $zone['moreUrl']);
        self::assertSame('/typo3/module/content/records?id=10&table=tt_content&displayMode=canvas&filters=1', $zone['filterUrl']);
        self::assertSame(2, $zone['filters']['activeCount']);

        self::assertSame([
            'visible' => 1,
            'hidden' => 1,
            'scheduled' => 0,
            'expired' => 0,
            'workspace' => 1,
        ], $zone['stateSummary']);

        $first = $zone['records'][0];
        self::assertSame('tt_content:10', $first['cardId']);
        self::assertSame('visible', $first['state']);
        self::assertSame('visible', $first['stateWhenShown']);
        self::assertSame('hero banner hero banner über uns 10', $first['searchText']);
        self::assertSame(0, $first['relationCount']);
        self::assertSame([], $first['related']);

        $second = $zone['records'][1];
        self::assertSame('tt_content:12', $second['cardId']);
        self::assertSame('hidden', $second['state']);
        self::assertSame('scheduled', $second['stateWhenShown']);
        self::assertSame('draft move 42 12', $second['searchText']);
        self::assertSame(0, $second['relationCount']);
        self::assertSame([], $second['related']);
    }

    #[Test]
    public function buildZoneClearsMoreUrlAndFilterUrlWhenDisabledOrNotApplicable(): void
    {
        $subject = $this->createSubject([]);

        $entryWithFilters = [
            'tableName' => 'tt_content',
            'tableLabel' => 'Page Content',
            'recordCount' => 10,
            'singleTableUrl' => '/single',
            'filters' => ['items' => [['id' => 'title']]],
            'records' => [['uid' => 1, 'title' => 'One', 'rawRecord' => ['uid' => 1]]],
        ];

        $disabledZone = $subject->buildZone($entryWithFilters, false, true, '/filter', 0);
        self::assertTrue($disabledZone['hasMore']);
        self::assertSame(9, $disabledZone['moreCount']);
        self::assertSame('', $disabledZone['moreUrl']);
        self::assertSame('', $disabledZone['filterUrl']);

        $singleTableZone = $subject->buildZone($entryWithFilters, true, false, '/filter', 1);
        self::assertFalse($singleTableZone['hasMore']);
        self::assertSame(9, $singleTableZone['moreCount']);
        self::assertSame('', $singleTableZone['moreUrl']);
        self::assertSame('/filter', $singleTableZone['filterUrl']);
        self::assertSame(1, $singleTableZone['filters']['activeCount']);

        $noFiltersEntry = $entryWithFilters;
        $noFiltersEntry['recordCount'] = 0;
        $noFiltersEntry['filters'] = ['items' => []];
        $noFiltersZone = $subject->buildZone($noFiltersEntry, false, false, '/filter', 0);
        self::assertFalse($noFiltersZone['hasMore']);
        self::assertSame(0, $noFiltersZone['moreCount']);
        self::assertSame('', $noFiltersZone['moreUrl']);
        self::assertSame('', $noFiltersZone['filterUrl']);
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['BE_USER']);
        parent::tearDown();
    }

    #[Test]
    public function buildSearchTextOmitsUnreadableExcludeFieldsFromDisplayValues(): void
    {
        $schema = new TcaSchema('pages', new FieldCollection([
            'title' => new TextFieldType('title', ['type' => 'text']),
            'abstract' => new TextFieldType('abstract', ['type' => 'text', 'exclude' => true]),
        ]), []);

        $editor = self::createStub(BackendUserAuthentication::class);
        $editor->method('isAdmin')->willReturn(false);
        $editor->method('check')->willReturnCallback(
            static fn(string $type, string $value): bool => $type === 'tables_select' && $value === 'pages',
        );
        $GLOBALS['BE_USER'] = $editor;

        $subject = $this->createSubject(['pages' => $schema]);
        $zone = $subject->buildZone([
            'tableName' => 'pages',
            'tableLabel' => 'Pages',
            'recordCount' => 1,
            'records' => [[
                'uid' => 7,
                'title' => 'Public Page',
                'displayValues' => [
                    'title' => ['field' => 'title', 'isLabelField' => true, 'formatted' => 'Public Page'],
                    'abstract' => ['field' => 'abstract', 'isLabelField' => false, 'formatted' => 'Secret Abstract'],
                ],
                'rawRecord' => ['uid' => 7, 't3ver_oid' => 0],
            ]],
        ], false, false);

        self::assertStringNotContainsString('secret abstract', (string)$zone['records'][0]['searchText']);
        self::assertStringContainsString('public page', (string)$zone['records'][0]['searchText']);
    }

    /**
     * @param array<string, TcaSchema> $schemata
     */
    private function createSubject(array $schemata): CanvasZoneBuilder
    {
        $tcaSchemaFactory = self::createStub(TcaSchemaFactory::class);
        $tcaSchemaFactory->method('has')->willReturnCallback(
            static fn(string $name): bool => isset($schemata[$name]),
        );
        $tcaSchemaFactory->method('get')->willReturnCallback(
            static fn(string $name): TcaSchema => $schemata[$name],
        );

        $context = new Context();
        $context->setAspect('date', new DateTimeAspect(new \DateTimeImmutable('@' . self::NOW)));

        return new CanvasZoneBuilder(
            $tcaSchemaFactory,
            $context,
            new RecordSortingService(),
            new RecordFieldPermissionService($tcaSchemaFactory, new TcaTableConfigurationService()),
        );
    }

    private function createSchema(
        string $name,
        ?string $disabledField,
        ?string $startTimeField,
        ?string $endTimeField,
    ): TcaSchema {
        $fields = [];
        $enableColumns = [];
        if ($disabledField !== null) {
            $fields[$disabledField] = new CheckboxFieldType($disabledField, []);
            $enableColumns['disabled'] = $disabledField;
        }
        if ($startTimeField !== null) {
            $fields[$startTimeField] = new DateTimeFieldType($startTimeField, []);
            $enableColumns['starttime'] = $startTimeField;
        }
        if ($endTimeField !== null) {
            $fields[$endTimeField] = new DateTimeFieldType($endTimeField, []);
            $enableColumns['endtime'] = $endTimeField;
        }

        return new TcaSchema(
            $name,
            new FieldCollection($fields),
            $enableColumns !== [] ? ['enablecolumns' => $enableColumns] : [],
        );
    }
}
