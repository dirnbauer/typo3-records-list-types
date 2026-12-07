<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Tests\Functional\Canvas;

use PHPUnit\Framework\Attributes\Test;
use Webconsulting\RecordsListTypes\Controller\RecordListController;
use Webconsulting\RecordsListTypes\Service\Canvas\CanvasLayoutRepository;
use Webconsulting\RecordsListTypes\Service\ViewTypeRegistry;
use Webconsulting\RecordsListTypes\Tests\Functional\Filter\AbstractRecordFilterTestCase;
use Webconsulting\RecordsListTypes\Tests\Functional\Filter\Fixtures\QueryLog\QueryLog;
use Webconsulting\RecordsListTypes\Tests\Functional\Filter\Fixtures\QueryLog\QueryLogMiddleware;

/**
 * Verifies the database query cost of loading saved Canvas arrangements:
 * exactly one query per request when `persistLayout` is on (independent of
 * card or table count), and zero queries when `persistLayout` is off.
 */
final class CanvasLayoutCostTest extends AbstractRecordFilterTestCase
{
    private const string CANVAS_FIXTURE_TSCONFIG = <<<'TS'
mod.web_list.viewMode.allowed := addToList(canvas)
mod.web_list.viewMode.types.canvas.templateRootPath = EXT:test_canvas_fixture/Resources/Private/Templates/
TS;

    protected array $testExtensionsToLoad = [
        'webconsulting/records-list-types',
        __DIR__ . '/../Filter/Fixtures/Extensions/test_filter_fixture',
        __DIR__ . '/../Fixtures/Extensions/test_canvas_fixture',
    ];

    protected array $configurationToUseInTestInstance = [
        'DB' => [
            'globalDriverMiddlewares' => [
                'records-list-types/query-log' => [
                    'target' => QueryLogMiddleware::class,
                ],
            ],
        ],
    ];

    protected function setPageTsConfig(int $pageId, string $tsConfig): void
    {
        parent::setPageTsConfig($pageId, $tsConfig);
        $this->get(ViewTypeRegistry::class)->clearCache();
    }

    #[Test]
    public function loadingSavedArrangementCostsExactlyOneQueryRegardlessOfCardsAndTables(): void
    {
        $this->setPageTsConfig(self::SECOND_STORAGE, self::CANVAS_FIXTURE_TSCONFIG);
        $repository = $this->get(CanvasLayoutRepository::class);

        $firstUid = $this->add('tt_content', 'c1', ['header' => 'Card 1', 'CType' => 'text'], self::SECOND_STORAGE);
        $repository->mergeSave(self::ADMIN, self::SECOND_STORAGE, '*', [
            'tt_content:' . $firstUid => [16, 32],
        ]);

        self::assertSame(1, $this->countLayoutQueries(self::SECOND_STORAGE));

        // Add more tables and cards with saved positions; layout loading must still run one query.
        $positions = [];
        for ($i = 2; $i <= 15; $i++) {
            $uid = $this->add('tt_content', 'c' . $i, ['header' => 'Card ' . $i, 'CType' => 'text'], self::SECOND_STORAGE);
            $positions['tt_content:' . $uid] = [$i * 16, $i * 8];
        }
        for ($i = 1; $i <= 5; $i++) {
            $catUid = $this->add('sys_category', 'cat' . $i, ['title' => 'Category ' . $i], self::SECOND_STORAGE);
            $positions['sys_category:' . $catUid] = [$i * 24, 64];
            $userUid = $this->add('fe_users', 'u' . $i, ['username' => 'user_' . $i, 'name' => 'User ' . $i], self::SECOND_STORAGE);
            $positions['fe_users:' . $userUid] = [$i * 32, 128];
        }
        $repository->mergeSave(self::ADMIN, self::SECOND_STORAGE, '*', $positions);

        self::assertSame(1, $this->countLayoutQueries(self::SECOND_STORAGE));
    }

    #[Test]
    public function disablingPersistLayoutRunsZeroLayoutQueries(): void
    {
        $this->setPageTsConfig(
            self::SECOND_STORAGE,
            self::CANVAS_FIXTURE_TSCONFIG . "\nmod.web_list.canvasView.persistLayout = 0",
        );
        $uid = $this->add('tt_content', 'c1', ['header' => 'Card 1', 'CType' => 'text'], self::SECOND_STORAGE);
        $this->get(CanvasLayoutRepository::class)->mergeSave(self::ADMIN, self::SECOND_STORAGE, '*', [
            'tt_content:' . $uid => [16, 32],
        ]);

        self::assertSame(0, $this->countLayoutQueries(self::SECOND_STORAGE));
    }

    private function countLayoutQueries(int $pageId): int
    {
        $request = $this->createListRequest($pageId, ['displayMode' => 'canvas']);
        $controller = $this->get(RecordListController::class);
        self::assertInstanceOf(RecordListController::class, $controller);

        QueryLog::start();
        $response = $controller->mainAction($request);
        $statements = QueryLog::stop();

        self::assertSame(200, $response->getStatusCode());

        return count(array_filter(
            $statements,
            static fn(string $sql): bool => str_contains(strtolower($sql), CanvasLayoutRepository::TABLE_NAME),
        ));
    }
}
