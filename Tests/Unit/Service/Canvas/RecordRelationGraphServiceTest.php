<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Tests\Unit\Service\Canvas;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Schema\TcaSchemaFactory;
use Webconsulting\RecordsListTypes\Service\Canvas\RecordRelationGraphService;
use Webconsulting\RecordsListTypes\Service\RecordFieldPermissionService;
use Webconsulting\RecordsListTypes\Service\RecordSortingService;
use Webconsulting\RecordsListTypes\Service\TcaTableConfigurationService;

final class RecordRelationGraphServiceTest extends TestCase
{
    #[Test]
    public function buildGraphReturnsEmptyGraphForFewerThanTwoCardsWithoutDatabaseAccess(): void
    {
        $connectionPool = $this->createMock(ConnectionPool::class);
        $connectionPool->expects($this->never())->method('getConnectionForTable');

        $tcaSchemaFactory = self::createStub(TcaSchemaFactory::class);
        $tcaConfigService = new TcaTableConfigurationService();
        $subject = new RecordRelationGraphService(
            $connectionPool,
            new Context(),
            $tcaSchemaFactory,
            $tcaConfigService,
            new RecordSortingService(),
            new RecordFieldPermissionService($tcaSchemaFactory, $tcaConfigService),
        );

        $graph = $subject->buildGraph([
            [
                'id' => 'tt_content',
                'tableName' => 'tt_content',
                'title' => 'Page Content',
                'records' => [
                    [
                        'uid' => 10,
                        'cardId' => 'tt_content:10',
                        'title' => 'Only Card',
                        'rawRecord' => ['uid' => 10, 't3ver_oid' => 0, 't3ver_wsid' => 0],
                    ],
                ],
            ],
        ], null, 0);

        self::assertSame([], $graph['links']);
        self::assertSame(['tt_content:10' => 0], $graph['relationCountByCard']);
        self::assertSame(['tt_content:10' => []], $graph['relatedByCard']);
    }

    #[Test]
    public function applyGraphToZonesUpdatesRecordsWithoutMutatingOriginalTableEntry(): void
    {
        $tcaSchemaFactory = self::createStub(TcaSchemaFactory::class);
        $tcaConfigService = new TcaTableConfigurationService();
        $subject = new RecordRelationGraphService(
            self::createStub(ConnectionPool::class),
            new Context(),
            $tcaSchemaFactory,
            $tcaConfigService,
            new RecordSortingService(),
            new RecordFieldPermissionService($tcaSchemaFactory, $tcaConfigService),
        );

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
                    [
                        'uid' => 10,
                        'cardId' => 'tt_content:10',
                        'title' => 'Alpha',
                        'rawRecord' => ['uid' => 10, 't3ver_oid' => 0, 't3ver_wsid' => 0],
                    ],
                    [
                        'uid' => 11,
                        'cardId' => 'tt_content:11',
                        'title' => 'Beta',
                        'rawRecord' => ['uid' => 11, 't3ver_oid' => 0, 't3ver_wsid' => 0],
                    ],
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
}
