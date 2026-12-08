<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Tests\Functional\Canvas;

use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\StreamInterface;
use TYPO3\CMS\Backend\Routing\Router;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Database\Schema\SchemaMigrator;
use TYPO3\CMS\Core\Database\Schema\SqlReader;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Http\Stream;
use Webconsulting\RecordsListTypes\Constants;
use Webconsulting\RecordsListTypes\Controller\Ajax\CanvasLayoutController;
use Webconsulting\RecordsListTypes\Service\Canvas\CanvasLayoutRepository;
use Webconsulting\RecordsListTypes\Service\Canvas\CanvasLayoutValidator;
use Webconsulting\RecordsListTypes\Service\ViewTypeRegistry;
use Webconsulting\RecordsListTypes\Tests\Functional\Filter\AbstractRecordFilterTestCase;

/**
 * Functional tests for Canvas card arrangement storage, AJAX endpoints,
 * authorisation/validation rejections, concurrency, workspace position identity,
 * missing table degradation, and Database Analyzer schema compatibility.
 */
final class CanvasLayoutTest extends AbstractRecordFilterTestCase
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

    protected function setPageTsConfig(int $pageId, string $tsConfig): void
    {
        parent::setPageTsConfig($pageId, $tsConfig);
        $this->get(ViewTypeRegistry::class)->clearCache();
    }

    #[Test]
    public function ajaxRoutesLifecycleIsolationAndEvictionCapWork(): void
    {
        // 1. AJAX routes registered as POST inheriting Records module access.
        $router = $this->get(Router::class);
        foreach ([
            Constants::AJAX_ROUTE_CANVAS_LAYOUT_SAVE => '/ajax/records-list-types/canvas-layout/save',
            Constants::AJAX_ROUTE_CANVAS_LAYOUT_RESET => '/ajax/records-list-types/canvas-layout/reset',
        ] as $routeIdentifier => $expectedPath) {
            $route = $router->getRoute($routeIdentifier);
            self::assertNotNull($route, 'Expected AJAX route ' . $routeIdentifier);
            self::assertSame($expectedPath, $route->getPath());
            self::assertSame(['POST'], $route->getMethods());
            self::assertSame(Constants::MODULE_ROUTE, $route->getOption('inheritAccessFromModule'));
        }

        $this->setPageTsConfig(self::STORAGE, self::CANVAS_FIXTURE_TSCONFIG);
        $this->setPageTsConfig(self::SECOND_STORAGE, self::CANVAS_FIXTURE_TSCONFIG);
        $repository = $this->get(CanvasLayoutRepository::class);

        // 2. Save, merge, reset, and idempotent second reset.
        self::assertSame(
            ['status' => 200, 'body' => ['success' => true], 'allow' => ''],
            $this->callSave(['pageId' => self::STORAGE, 'scope' => '*', 'positions' => ['tt_content:1' => [10, 20], 'sys_category:2' => [-40, 80]]]),
        );
        self::assertSame(
            200,
            $this->callSave(['pageId' => self::STORAGE, 'scope' => '*', 'positions' => ['tt_content:1' => [300, 400], 'tt_content:3' => [0, -16]]])['status'],
        );
        $loaded = $repository->load(self::ADMIN, self::STORAGE, '*');
        self::assertTrue($loaded['persistent']);
        self::assertTrue($loaded['hasSavedLayout']);
        self::assertSame(['sys_category:2' => [-40, 80], 'tt_content:1' => [300, 400], 'tt_content:3' => [0, -16]], $loaded['positions']);

        self::assertSame(200, $this->callReset(['pageId' => self::STORAGE, 'scope' => '*'])['status']);
        $afterReset = $repository->load(self::ADMIN, self::STORAGE, '*');
        self::assertTrue($afterReset['persistent']);
        self::assertFalse($afterReset['hasSavedLayout']);
        self::assertSame([], $afterReset['positions']);
        self::assertSame(200, $this->callReset(['pageId' => self::STORAGE, 'scope' => '*'])['status']);

        // 3. Isolation per user, page and scope.
        self::assertSame(200, $this->callSave(['pageId' => self::STORAGE, 'scope' => '*', 'positions' => ['tt_content:1' => [10, 10]]])['status']);
        self::assertSame(200, $this->callSave(['pageId' => self::STORAGE, 'scope' => 'tt_content', 'positions' => ['tt_content:1' => [20, 20]]])['status']);
        self::assertSame(200, $this->callSave(['pageId' => self::SECOND_STORAGE, 'scope' => '*', 'positions' => ['tt_content:1' => [30, 30]]])['status']);
        $this->logIn(self::EDITOR);
        self::assertSame(200, $this->callSave(['pageId' => self::STORAGE, 'scope' => '*', 'positions' => ['tt_content:1' => [40, 40]]])['status']);

        self::assertSame(['tt_content:1' => [10, 10]], $repository->load(self::ADMIN, self::STORAGE, '*')['positions']);
        self::assertSame(['tt_content:1' => [20, 20]], $repository->load(self::ADMIN, self::STORAGE, 'tt_content')['positions']);
        self::assertSame(['tt_content:1' => [30, 30]], $repository->load(self::ADMIN, self::SECOND_STORAGE, '*')['positions']);
        self::assertSame(['tt_content:1' => [40, 40]], $repository->load(self::EDITOR, self::STORAGE, '*')['positions']);

        self::assertSame(200, $this->callReset(['pageId' => self::STORAGE, 'scope' => '*'])['status']);
        self::assertFalse($repository->load(self::EDITOR, self::STORAGE, '*')['hasSavedLayout']);
        self::assertSame(['tt_content:1' => [10, 10]], $repository->load(self::ADMIN, self::STORAGE, '*')['positions']);

        // 4. Eviction cap at 2 000 entries evicts oldest untouched entries first while preserving refreshed ones.
        $this->logIn(self::ADMIN);
        self::assertSame(200, $this->callReset(['pageId' => self::STORAGE, 'scope' => '*'])['status']);
        for ($batch = 0; $batch < 5; $batch++) {
            $positions = [];
            for ($i = 1; $i <= 400; $i++) {
                $uid = $batch * 400 + $i;
                $positions['tt_content:' . $uid] = [$uid, $uid];
            }
            self::assertSame(200, $this->callSave(['pageId' => self::STORAGE, 'scope' => '*', 'positions' => $positions])['status']);
        }
        $overflowBatch = ['tt_content:1' => [999, 999]];
        for ($uid = 2001; $uid <= 2010; $uid++) {
            $overflowBatch['tt_content:' . $uid] = [$uid, -$uid];
        }
        self::assertSame(200, $this->callSave(['pageId' => self::STORAGE, 'scope' => '*', 'positions' => $overflowBatch])['status']);

        $capped = $repository->load(self::ADMIN, self::STORAGE, '*');
        self::assertCount(CanvasLayoutRepository::MAX_STORED_POSITIONS, $capped['positions']);
        self::assertSame([999, 999], $capped['positions']['tt_content:1'] ?? null);
        self::assertArrayNotHasKey('tt_content:2', $capped['positions']);
        self::assertArrayNotHasKey('tt_content:11', $capped['positions']);
        self::assertSame([12, 12], $capped['positions']['tt_content:12'] ?? null);
        self::assertSame([2010, -2010], $capped['positions']['tt_content:2010'] ?? null);
    }

    #[Test]
    public function saveAndResetRejectUnauthorizedRequestsAndKeepUnknownAndUnreadableTablesIndistinguishable(): void
    {
        $this->setPageTsConfig(self::STORAGE, self::CANVAS_FIXTURE_TSCONFIG);
        $this->setPageTsConfig(self::RESTRICTED_STORAGE, self::CANVAS_FIXTURE_TSCONFIG);
        $this->setPageTsConfig(self::SECOND_STORAGE, self::CANVAS_FIXTURE_TSCONFIG . "\nmod.web_list.canvasView.persistLayout = 0");

        $outsideMountPageId = 20;
        $this->connection('pages')->insert('pages', [
            'uid' => $outsideMountPageId, 'pid' => 0, 'title' => 'Outside Mount', 'slug' => '/outside',
            'doktype' => 254, 'is_siteroot' => 0, 'sorting' => 1024, 'perms_userid' => 1, 'perms_groupid' => 1,
            'perms_user' => 31, 'perms_group' => 31, 'perms_everybody' => 0, 'TSconfig' => self::CANVAS_FIXTURE_TSCONFIG,
        ]);

        // Group/user without Records module access.
        $this->connection('be_groups')->insert('be_groups', [
            'uid' => 2, 'pid' => 0, 'title' => 'No Records Module', 'tables_select' => 'pages,tt_content',
            'tables_modify' => 'pages,tt_content', 'pagetypes_select' => '1,254', 'non_exclude_fields' => '',
            'db_mountpoints' => '1', 'workspace_perms' => 1, 'groupMods' => '',
        ]);
        $this->connection('be_users')->insert('be_users', [
            'uid' => 3, 'pid' => 0, 'username' => 'no-module-user', 'password' => '', 'admin' => 0, 'disable' => 0, 'usergroup' => '2', 'workspace_perms' => 1,
        ]);

        // Group/user with Records module access but without read access to fe_users or be_users.
        $this->connection('be_groups')->insert('be_groups', [
            'uid' => 3, 'pid' => 0, 'title' => 'No FeUsers', 'tables_select' => 'pages,tt_content',
            'tables_modify' => 'pages,tt_content', 'pagetypes_select' => '1,254', 'non_exclude_fields' => '',
            'db_mountpoints' => '1', 'workspace_perms' => 1, 'groupMods' => 'records',
        ]);
        $this->connection('be_users')->insert('be_users', [
            'uid' => 4, 'pid' => 0, 'username' => 'limited-tables-user', 'password' => '', 'admin' => 0, 'disable' => 0, 'usergroup' => '3', 'workspace_perms' => 1,
        ]);

        $validSave = ['pageId' => self::STORAGE, 'scope' => '*', 'positions' => ['tt_content:1' => [10, 20]]];
        $validReset = ['pageId' => self::STORAGE, 'scope' => '*'];

        // 1. Wrong HTTP method -> 405 Allow: POST.
        $wrongSave = $this->callSave($validSave, 'GET');
        $this->assertErrorResponse($wrongSave, 405);
        self::assertSame('POST', $wrongSave['allow']);
        $wrongReset = $this->callReset($validReset, 'GET');
        $this->assertErrorResponse($wrongReset, 405);
        self::assertSame('POST', $wrongReset['allow']);

        // 2. Not logged in -> 401.
        $previousUser = $GLOBALS['BE_USER'] ?? null;
        unset($GLOBALS['BE_USER']);
        try {
            $this->assertErrorResponse($this->callSave($validSave), 401);
            $this->assertErrorResponse($this->callReset($validReset), 401);
        } finally {
            $GLOBALS['BE_USER'] = $previousUser;
        }

        // 3. No Records module access -> 403.
        $this->logIn(3);
        $this->assertErrorResponse($this->callSave($validSave), 403);
        $this->assertErrorResponse($this->callReset($validReset), 403);

        // 4. Unreadable page & outside web mount -> 403 for editor, 200 for admin.
        $this->logIn(self::EDITOR);
        self::assertSame(200, $this->callSave($validSave)['status']);
        $this->assertErrorResponse($this->callSave(['pageId' => self::RESTRICTED_STORAGE, 'scope' => '*', 'positions' => ['tt_content:1' => [10, 20]]]), 403);
        $this->assertErrorResponse($this->callReset(['pageId' => self::RESTRICTED_STORAGE, 'scope' => '*']), 403);
        $this->assertErrorResponse($this->callSave(['pageId' => $outsideMountPageId, 'scope' => '*', 'positions' => ['tt_content:1' => [10, 20]]]), 403);
        $this->assertErrorResponse($this->callReset(['pageId' => $outsideMountPageId, 'scope' => '*']), 403);

        $this->logIn(self::ADMIN);
        self::assertSame(200, $this->callSave(['pageId' => $outsideMountPageId, 'scope' => '*', 'positions' => ['tt_content:1' => [10, 20]]])['status']);

        // 5. Page 0 -> 403 for editor, 200 for admin when canvas enabled on page 0.
        $this->connection('be_users')->update('be_users', ['TSconfig' => 'page.mod.web_list.viewMode.allowed := addToList(canvas)'], ['uid' => self::EDITOR]);
        $this->logIn(self::EDITOR);
        $this->get(CacheManager::class)->getCache('runtime')->flush();
        $this->assertErrorResponse($this->callSave(['pageId' => 0, 'scope' => '*', 'positions' => ['pages:1' => [10, 20]]]), 403);
        $this->assertErrorResponse($this->callReset(['pageId' => 0, 'scope' => '*']), 403);

        $this->connection('be_users')->update('be_users', ['TSconfig' => 'page.mod.web_list.viewMode.allowed := addToList(canvas)'], ['uid' => self::ADMIN]);
        $this->logIn(self::ADMIN);
        $this->get(CacheManager::class)->getCache('runtime')->flush();
        self::assertSame(200, $this->callSave(['pageId' => 0, 'scope' => '*', 'positions' => ['pages:1' => [10, 20]]])['status']);
        self::assertSame(200, $this->callReset(['pageId' => 0, 'scope' => '*'])['status']);

        $this->connection('be_users')->update('be_users', ['TSconfig' => ''], ['uid' => self::ADMIN]);
        $this->logIn(self::ADMIN);
        $this->get(CacheManager::class)->getCache('runtime')->flush();

        // 6. Canvas disallowed on page (ROOT_PAGE) and persistLayout = 0 (SECOND_STORAGE) -> 403.
        $this->assertErrorResponse($this->callSave(['pageId' => self::ROOT_PAGE, 'scope' => '*', 'positions' => ['tt_content:1' => [10, 20]]]), 403);
        $this->assertErrorResponse($this->callReset(['pageId' => self::ROOT_PAGE, 'scope' => '*']), 403);
        $this->assertErrorResponse($this->callSave(['pageId' => self::SECOND_STORAGE, 'scope' => '*', 'positions' => ['tt_content:1' => [10, 20]]]), 403);
        $this->assertErrorResponse($this->callReset(['pageId' => self::SECOND_STORAGE, 'scope' => '*']), 403);

        // 7. Table permission oracle check: unknown, unreadable and admin-only tables produce identical responses.
        $this->connection('pages')->update('pages', ['perms_everybody' => 31], ['uid' => self::ROOT_PAGE]);
        $this->connection('pages')->update('pages', ['perms_everybody' => 31], ['uid' => self::STORAGE]);
        $this->logIn(4);

        $saveUnknown = $this->callSave(['pageId' => self::STORAGE, 'scope' => 'tx_unknown_table', 'positions' => []]);
        $saveUnreadable = $this->callSave(['pageId' => self::STORAGE, 'scope' => 'fe_users', 'positions' => []]);
        $saveAdminOnly = $this->callSave(['pageId' => self::STORAGE, 'scope' => 'be_users', 'positions' => []]);
        $this->assertErrorResponse($saveUnknown, 403);
        self::assertSame($saveUnknown, $saveUnreadable);
        self::assertSame($saveUnknown, $saveAdminOnly);

        $resetUnknown = $this->callReset(['pageId' => self::STORAGE, 'scope' => 'tx_unknown_table']);
        $resetUnreadable = $this->callReset(['pageId' => self::STORAGE, 'scope' => 'fe_users']);
        $resetAdminOnly = $this->callReset(['pageId' => self::STORAGE, 'scope' => 'be_users']);
        $this->assertErrorResponse($resetUnknown, 403);
        self::assertSame($resetUnknown, $resetUnreadable);
        self::assertSame($resetUnknown, $resetAdminOnly);

        $keyUnknown = $this->callSave(['pageId' => self::STORAGE, 'scope' => '*', 'positions' => ['tx_unknown_table:1' => [10, 20]]]);
        $keyUnreadable = $this->callSave(['pageId' => self::STORAGE, 'scope' => '*', 'positions' => ['fe_users:1' => [10, 20]]]);
        $keyAdminOnly = $this->callSave(['pageId' => self::STORAGE, 'scope' => '*', 'positions' => ['be_users:1' => [10, 20]]]);
        $this->assertErrorResponse($keyUnknown, 400);
        self::assertSame($keyUnknown, $keyUnreadable);
        self::assertSame($keyUnknown, $keyAdminOnly);

        self::assertSame(200, $this->callSave(['pageId' => self::STORAGE, 'scope' => 'tt_content', 'positions' => ['tt_content:1' => [10, 20]]])['status']);
        self::assertSame(200, $this->callSave(['pageId' => self::STORAGE, 'scope' => '*', 'positions' => ['tt_content:1' => [30, 40]]])['status']);
    }

    #[Test]
    public function saveAndResetRejectInvalidAndOversizedPayloadsWithoutMutatingStoredLayout(): void
    {
        $this->setPageTsConfig(self::STORAGE, self::CANVAS_FIXTURE_TSCONFIG);
        $repository = $this->get(CanvasLayoutRepository::class);
        self::assertSame(200, $this->callSave(['pageId' => self::STORAGE, 'scope' => '*', 'positions' => ['tt_content:1' => [10, 20]]])['status']);

        // Unknown table in scope -> 403; syntactically invalid scope -> 400.
        $this->assertErrorResponse($this->callSave(['pageId' => self::STORAGE, 'scope' => 'tx_unknown_table', 'positions' => []]), 403);
        $this->assertErrorResponse($this->callReset(['pageId' => self::STORAGE, 'scope' => 'tx_unknown_table']), 403);
        $this->assertErrorResponse($this->callSave(['pageId' => self::STORAGE, 'scope' => 'TT_CONTENT', 'positions' => []]), 400);
        $this->assertErrorResponse($this->callReset(['pageId' => self::STORAGE, 'scope' => 'TT_CONTENT']), 400);

        // Malformed JSON, invalid top-level fields, mismatched table scope, malformed keys/coords.
        $invalidBodies = [
            '{invalid json',
            '[]',
            '{"pageId":-1,"scope":"*","positions":{}}',
            '{"pageId":"10","scope":"*","positions":{}}',
            '{"pageId":10,"scope":"*","positions":[]}',
            '{"pageId":10,"scope":"*"}',
            '{"pageId":10,"scope":"tt_content","positions":{"sys_category:1":[10,20]}}',
            '{"pageId":10,"scope":"*","positions":{"tt_content":[10,20]}}',
            '{"pageId":10,"scope":"*","positions":{"tt_content:abc":[10,20]}}',
            '{"pageId":10,"scope":"*","positions":{"tt_content:0":[10,20]}}',
            '{"pageId":10,"scope":"*","positions":{"tt_content:01":[10,20]}}',
            '{"pageId":10,"scope":"*","positions":{"tt_content:2147483648":[10,20]}}',
            '{"pageId":10,"scope":"*","positions":{"tt_content:' . str_repeat('9', 200) . '":[10,20]}}',
            '{"pageId":10,"scope":"*","positions":{"TT_CONTENT:1":[10,20]}}',
            '{"pageId":10,"scope":"*","positions":{"tx_nonexistent:1":[10,20]}}',
            '{"pageId":10,"scope":"*","positions":{"tt_content:1":[10.5,20]}}',
            '{"pageId":10,"scope":"*","positions":{"tt_content:1":[10.0,20]}}',
            '{"pageId":10,"scope":"*","positions":{"tt_content:1":["10",20]}}',
            '{"pageId":10,"scope":"*","positions":{"tt_content:1":[10]}}',
            '{"pageId":10,"scope":"*","positions":{"tt_content:1":[10,20,30]}}',
            '{"pageId":10,"scope":"*","positions":{"tt_content:1":{"0":10,"1":20}}}',
            '{"pageId":10,"scope":"*","positions":{"tt_content:1":[100001,0]}}',
            '{"pageId":10,"scope":"*","positions":{"tt_content:1":[0,-100001]}}',
            '{"pageId":10,"scope":"*","positions":{"tt_content:1":[99,99],"tt_content:2":[100001,0]}}',
        ];
        foreach ($invalidBodies as $rawBody) {
            $this->assertErrorResponse($this->callRawSave($rawBody), 400);
        }

        // More than 500 positions in one request -> 400.
        $tooMany = [];
        for ($i = 1; $i <= CanvasLayoutValidator::MAX_POSITIONS_PER_REQUEST + 1; $i++) {
            $tooMany['tt_content:' . $i] = [$i, $i];
        }
        $tooManyResponse = $this->callSave(['pageId' => self::STORAGE, 'scope' => '*', 'positions' => $tooMany]);
        $this->assertErrorResponse($tooManyResponse, 400);
        self::assertStringContainsString('500', $this->asString($tooManyResponse['body']['message'] ?? null));

        // Oversized streaming body (> 64 KiB) stops reading immediately and returns 413.
        $oversizedBody = '{"pageId":' . self::STORAGE . ',"scope":"*","positions":{"tt_content:1":[0,0]},"padding":"' . str_repeat('x', 200_000) . '"}';
        $spyStream = new class ($oversizedBody) implements StreamInterface {
            private int $position = 0;
            public int $bytesRead = 0;

            public function __construct(private readonly string $content) {}

            public function __toString(): string
            {
                $this->bytesRead = strlen($this->content);
                $this->position = strlen($this->content);
                return $this->content;
            }

            public function close(): void {}
            public function detach()
            {
                return null;
            }
            public function getSize(): ?int
            {
                return null;
            }
            public function tell(): int
            {
                return $this->position;
            }
            public function eof(): bool
            {
                return $this->position >= strlen($this->content);
            }
            public function isSeekable(): bool
            {
                return false;
            }
            public function seek(int $offset, int $whence = SEEK_SET): void {}
            public function rewind(): void
            {
                $this->position = 0;
            }
            public function isWritable(): bool
            {
                return false;
            }
            public function write(string $string): int
            {
                return 0;
            }
            public function isReadable(): bool
            {
                return true;
            }
            public function read(int $length): string
            {
                $chunk = substr($this->content, $this->position, $length);
                $this->position += strlen($chunk);
                $this->bytesRead += strlen($chunk);
                return $chunk;
            }
            public function getContents(): string
            {
                return $this->read(strlen($this->content) - $this->position);
            }
            public function getMetadata(?string $key = null): mixed
            {
                return $key === null ? [] : null;
            }
        };
        $controller = $this->get(CanvasLayoutController::class);
        self::assertInstanceOf(CanvasLayoutController::class, $controller);
        $oversizedRequest = (new ServerRequest(
            'https://example.test/typo3/ajax/records-list-types/canvas-layout/save',
            'POST',
            $spyStream,
            ['Content-Type' => 'application/json'],
        ))->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE);
        $this->assertErrorResponse($this->decodeResponse($controller->saveAction($oversizedRequest)), 413);
        self::assertLessThanOrEqual(65_537, $spyStream->bytesRead);

        // None of the rejected requests mutated the stored layout.
        self::assertSame(['tt_content:1' => [10, 20]], $repository->load(self::ADMIN, self::STORAGE, '*')['positions']);

        // Positive boundary: a full 500-position batch with long table names fits within 64 KiB and succeeds.
        $fullBatch = [];
        for ($i = 1; $i <= CanvasLayoutValidator::MAX_POSITIONS_PER_REQUEST; $i++) {
            $fullBatch[self::ITEM_TABLE . ':' . (1_000_000_000 + $i)] = [-100_000, 100_000];
        }
        $fullBatchBody = json_encode(['pageId' => self::STORAGE, 'scope' => '*', 'positions' => $fullBatch], JSON_THROW_ON_ERROR);
        self::assertLessThan(65_536, strlen($fullBatchBody));
        self::assertSame(200, $this->callRawSave($fullBatchBody)['status']);
    }

    #[Test]
    public function repositoryLoadSanitizesCorruptedRowsAndEnforcesJsonByteCeiling(): void
    {
        $repository = $this->get(CanvasLayoutRepository::class);
        $connection = $this->connection(CanvasLayoutRepository::TABLE_NAME);

        // 1. Corrupted keys, out-of-range coordinates, and > 2 000 entries are sanitized on load.
        $corrupted = [
            'not-a-card-key' => [10, 20],
            'tt_content:0' => [10, 20],
            'tt_content:01' => [10, 20],
            'tt_content:2147483648' => [10, 20],
            'tt_content:' . str_repeat('9', 100) => [10, 20],
            str_repeat('a', 65) . ':1' => [10, 20],
            'tt_content:1' => [100_001, 0],
            'tt_content:2' => [0, -100_001],
        ];
        for ($i = 10; $i < 2060; $i++) {
            $corrupted['tt_content:' . $i] = [$i, -$i];
        }
        $connection->insert(CanvasLayoutRepository::TABLE_NAME, [
            'be_user' => self::ADMIN, 'page_uid' => self::STORAGE, 'scope' => '*',
            'layout' => json_encode($corrupted, JSON_THROW_ON_ERROR), 'tstamp' => time(),
        ]);

        $loaded = $repository->load(self::ADMIN, self::STORAGE, '*');
        self::assertTrue($loaded['persistent']);
        self::assertTrue($loaded['hasSavedLayout']);
        self::assertCount(CanvasLayoutRepository::MAX_STORED_POSITIONS, $loaded['positions']);
        self::assertArrayNotHasKey('not-a-card-key', $loaded['positions']);
        self::assertArrayNotHasKey('tt_content:0', $loaded['positions']);
        self::assertArrayNotHasKey('tt_content:01', $loaded['positions']);
        self::assertArrayNotHasKey('tt_content:2147483648', $loaded['positions']);
        self::assertArrayNotHasKey('tt_content:1', $loaded['positions']);
        self::assertArrayNotHasKey('tt_content:2', $loaded['positions']);
        self::assertArrayNotHasKey('tt_content:10', $loaded['positions']);
        self::assertArrayNotHasKey('tt_content:59', $loaded['positions']);
        self::assertSame([60, -60], $loaded['positions']['tt_content:60'] ?? null);
        self::assertSame([2059, -2059], $loaded['positions']['tt_content:2059'] ?? null);

        // 2. 2 000 maximal-length entries decode cleanly; exact byte ceiling passes; +1 byte & oversized JSON refused.
        $maxTable = str_repeat('a', CanvasLayoutValidator::MAX_SCOPE_LENGTH);
        $maxEntries = [];
        for ($i = 0; $i < CanvasLayoutRepository::MAX_STORED_POSITIONS; $i++) {
            $maxEntries[$maxTable . ':' . (CanvasLayoutValidator::MAX_UID - $i)] = [CanvasLayoutValidator::MIN_COORDINATE, CanvasLayoutValidator::MIN_COORDINATE];
        }
        $maxValidJson = json_encode($maxEntries, JSON_THROW_ON_ERROR);
        self::assertSame(192_001, strlen($maxValidJson));
        self::assertLessThanOrEqual(CanvasLayoutRepository::MAX_STORED_JSON_BYTES, strlen($maxValidJson));
        $connection->update(CanvasLayoutRepository::TABLE_NAME, ['layout' => $maxValidJson], ['be_user' => self::ADMIN, 'page_uid' => self::STORAGE, 'scope' => '*']);
        $loadedMax = $repository->load(self::ADMIN, self::STORAGE, '*');
        self::assertCount(CanvasLayoutRepository::MAX_STORED_POSITIONS, $loadedMax['positions']);
        self::assertSame(
            [CanvasLayoutValidator::MIN_COORDINATE, CanvasLayoutValidator::MIN_COORDINATE],
            $loadedMax['positions'][$maxTable . ':' . CanvasLayoutValidator::MAX_UID] ?? null,
        );

        $baseJson = '{"tt_content:1":[10,20]}';
        $atLimitJson = $baseJson . str_repeat(' ', CanvasLayoutRepository::MAX_STORED_JSON_BYTES - strlen($baseJson));
        $connection->update(CanvasLayoutRepository::TABLE_NAME, ['layout' => $atLimitJson], ['be_user' => self::ADMIN, 'page_uid' => self::STORAGE, 'scope' => '*']);
        self::assertSame(['tt_content:1' => [10, 20]], $repository->load(self::ADMIN, self::STORAGE, '*')['positions']);

        $connection->update(CanvasLayoutRepository::TABLE_NAME, ['layout' => $atLimitJson . ' '], ['be_user' => self::ADMIN, 'page_uid' => self::STORAGE, 'scope' => '*']);
        $refused = $repository->load(self::ADMIN, self::STORAGE, '*');
        self::assertTrue($refused['persistent']);
        self::assertTrue($refused['hasSavedLayout']);
        self::assertSame([], $refused['positions']);

        // Subsequent mergeSave cleanly replaces the refused oversized row.
        self::assertTrue($repository->mergeSave(self::ADMIN, self::STORAGE, '*', ['tt_content:42' => [50, 60]]));
        self::assertSame(['tt_content:42' => [50, 60]], $repository->load(self::ADMIN, self::STORAGE, '*')['positions']);
    }

    #[Test]
    public function concurrentSaveWithSecondConnectionSucceedsWithoutLosingUpdates(): void
    {
        $this->setPageTsConfig(self::STORAGE, self::CANVAS_FIXTURE_TSCONFIG);
        $repository = $this->get(CanvasLayoutRepository::class);
        $connection = $this->connection(CanvasLayoutRepository::TABLE_NAME);
        $params = $connection->getParams();
        $driver = (string)($params['driver'] ?? '');

        self::assertSame(200, $this->callSave([
            'pageId' => self::STORAGE,
            'scope' => '*',
            'positions' => ['tt_content:1' => [10, 10]],
        ])['status']);

        $isSqlite = $driver === 'pdo_sqlite';
        $phases = $isSqlite
            ? [
                ['busyTimeout' => null, 'childLayout' => '{"tt_content:1":[100,100]}', 'parentCard' => 'tt_content:2', 'parentPos' => [200, 200], 'expected' => ['tt_content:1' => [100, 100], 'tt_content:2' => [200, 200]]],
                ['busyTimeout' => 0, 'childLayout' => '{"tt_content:1":[300,300]}', 'parentCard' => 'tt_content:3', 'parentPos' => [400, 400], 'expected' => ['tt_content:1' => [300, 300], 'tt_content:3' => [400, 400]]],
            ]
            : [
                ['busyTimeout' => null, 'childLayout' => '{"tt_content:1":[100,100]}', 'parentCard' => 'tt_content:2', 'parentPos' => [200, 200], 'expected' => ['tt_content:1' => [100, 100], 'tt_content:2' => [200, 200]]],
            ];

        $childScript = <<<'PHP'
$cfg = json_decode(stream_get_contents(STDIN), true, 16, JSON_THROW_ON_ERROR);
$table = $cfg['table'];
if ($cfg['driver'] === 'pdo_sqlite') {
    $pdo = new PDO('sqlite:' . $cfg['path']);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('PRAGMA busy_timeout = 5000');
    $pdo->exec('BEGIN IMMEDIATE');
    $stmt = $pdo->prepare("UPDATE {$table} SET layout = ? WHERE be_user = ? AND page_uid = ? AND scope = ?");
    $stmt->execute([$cfg['layout'], $cfg['beUser'], $cfg['pageUid'], $cfg['scope']]);
    fwrite(STDOUT, "LOCKED\n");
    fflush(STDOUT);
    usleep((int)$cfg['holdMicros']);
    $pdo->exec('COMMIT');
} elseif ($cfg['driver'] === 'mysqli') {
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $mysqli = new mysqli($cfg['host'], $cfg['user'], $cfg['password'], $cfg['dbname'], $cfg['port'] ?: 3306);
    $mysqli->begin_transaction();
    $select = $mysqli->prepare("SELECT uid FROM {$table} WHERE be_user = ? AND page_uid = ? AND scope = ? FOR UPDATE");
    $select->bind_param('iis', $cfg['beUser'], $cfg['pageUid'], $cfg['scope']);
    $select->execute();
    $select->get_result()->fetch_assoc();
    $update = $mysqli->prepare("UPDATE {$table} SET layout = ? WHERE be_user = ? AND page_uid = ? AND scope = ?");
    $update->bind_param('siis', $cfg['layout'], $cfg['beUser'], $cfg['pageUid'], $cfg['scope']);
    $update->execute();
    fwrite(STDOUT, "LOCKED\n");
    fflush(STDOUT);
    usleep((int)$cfg['holdMicros']);
    $mysqli->commit();
    $mysqli->close();
} elseif ($cfg['driver'] === 'pdo_pgsql') {
    $dsn = sprintf('pgsql:host=%s;port=%d;dbname=%s', $cfg['host'], $cfg['port'] ?: 5432, $cfg['dbname']);
    $pdo = new PDO($dsn, $cfg['user'], $cfg['password']);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->beginTransaction();
    $select = $pdo->prepare("SELECT uid FROM \"{$table}\" WHERE be_user = ? AND page_uid = ? AND scope = ? FOR UPDATE");
    $select->execute([$cfg['beUser'], $cfg['pageUid'], $cfg['scope']]);
    $select->fetch();
    $update = $pdo->prepare("UPDATE \"{$table}\" SET layout = ? WHERE be_user = ? AND page_uid = ? AND scope = ?");
    $update->execute([$cfg['layout'], $cfg['beUser'], $cfg['pageUid'], $cfg['scope']]);
    fwrite(STDOUT, "LOCKED\n");
    fflush(STDOUT);
    usleep((int)$cfg['holdMicros']);
    $pdo->commit();
} else {
    fwrite(STDERR, 'Unsupported driver: ' . $cfg['driver']);
    exit(2);
}
PHP;

        foreach ($phases as $phase) {
            if ($isSqlite && $phase['busyTimeout'] !== null) {
                $connection->executeStatement('PRAGMA busy_timeout = ' . $phase['busyTimeout']);
            }
            $childConfig = [
                'driver' => $driver, 'path' => (string)($params['path'] ?? ''), 'host' => (string)($params['host'] ?? '127.0.0.1'),
                'port' => (int)($params['port'] ?? 0), 'user' => (string)($params['user'] ?? ''), 'password' => (string)($params['password'] ?? ''),
                'dbname' => (string)($params['dbname'] ?? ''), 'table' => CanvasLayoutRepository::TABLE_NAME,
                'beUser' => self::ADMIN, 'pageUid' => self::STORAGE, 'scope' => '*', 'layout' => $phase['childLayout'], 'holdMicros' => 150_000,
            ];
            $process = proc_open([PHP_BINARY, '-r', $childScript], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            self::assertIsResource($process);

            try {
                fwrite($pipes[0], json_encode($childConfig, JSON_THROW_ON_ERROR));
                fclose($pipes[0]);
                if (fgets($pipes[1]) !== "LOCKED\n") {
                    self::fail('Child connection failed to acquire lock: ' . (string)stream_get_contents($pipes[2]));
                }
                $response = $this->callSave(['pageId' => self::STORAGE, 'scope' => '*', 'positions' => [$phase['parentCard'] => $phase['parentPos']]]);
                self::assertSame(200, $response['status'], 'Concurrent save must not fail: ' . json_encode($response['body']));
                self::assertSame(['success' => true], $response['body']);
            } finally {
                $stderr = is_resource($pipes[2]) ? (string)stream_get_contents($pipes[2]) : '';
                if (is_resource($pipes[1])) {
                    fclose($pipes[1]);
                }
                if (is_resource($pipes[2])) {
                    fclose($pipes[2]);
                }
                $exitCode = proc_close($process);
                if ($isSqlite && $phase['busyTimeout'] !== null) {
                    $connection->executeStatement('PRAGMA busy_timeout = 60000');
                }
            }

            self::assertSame(0, $exitCode, 'Child connection exited with error: ' . $stderr);
            self::assertSame($phase['expected'], $repository->load(self::ADMIN, self::STORAGE, '*')['positions']);
        }
    }

    #[Test]
    public function renderedCanvasConfigExposesOnlyVisibleCardPositionsHasSavedLayoutUrlsAndCanArrange(): void
    {
        $this->setPageTsConfig(self::STORAGE, self::CANVAS_FIXTURE_TSCONFIG);
        $this->setPageTsConfig(self::SECOND_STORAGE, self::CANVAS_FIXTURE_TSCONFIG);

        $this->connection('be_groups')->insert('be_groups', [
            'uid' => 4, 'pid' => 0, 'title' => 'Canvas Restricted Editor', 'tables_select' => 'pages,tt_content',
            'tables_modify' => 'pages,tt_content', 'pagetypes_select' => '1,254', 'non_exclude_fields' => '',
            'db_mountpoints' => '1', 'workspace_perms' => 1, 'groupMods' => 'records',
        ]);
        $this->connection('be_users')->insert('be_users', [
            'uid' => 5, 'pid' => 0, 'username' => 'canvas-limited-editor', 'password' => '', 'admin' => 0, 'disable' => 0, 'usergroup' => '4', 'workspace_perms' => 1,
        ]);
        $this->connection('pages')->update('pages', ['perms_everybody' => 31], ['uid' => self::STORAGE]);
        $this->connection('pages')->update('pages', ['perms_everybody' => 31], ['uid' => self::SECOND_STORAGE]);
        $this->connection('pages')->update('pages', ['perms_everybody' => 31], ['uid' => self::ROOT_PAGE]);

        $visibleUid = $this->add('tt_content', 'visible', ['header' => 'Visible Card', 'CType' => 'text'], self::STORAGE);
        $otherPageUid = $this->add('tt_content', 'otherPage', ['header' => 'Other Page Card', 'CType' => 'text'], self::SECOND_STORAGE);
        $deletedUid = $this->add('tt_content', 'deleted', ['header' => 'Deleted Card', 'CType' => 'text'], self::STORAGE);
        $this->deleteRecord('tt_content', $deletedUid);
        $unreadableTableUid = $this->add('fe_users', 'hiddenFromEditor', ['username' => 'secret', 'name' => 'Secret'], self::STORAGE);

        $repository = $this->get(CanvasLayoutRepository::class);
        $repository->mergeSave(5, self::STORAGE, '*', [
            'tt_content:' . $visibleUid => [128, 256],
            'tt_content:' . $otherPageUid => [10, 10],
            'tt_content:' . $deletedUid => [20, 20],
            'fe_users:' . $unreadableTableUid => [30, 30],
        ]);
        $repository->mergeSave(5, self::SECOND_STORAGE, 'tt_content', ['tt_content:999999' => [64, 64]]);

        $this->logIn(5);
        $config = $this->asAssoc($this->extractCanvasPayload($this->renderList(self::STORAGE, ['displayMode' => 'canvas'])->html)['config'] ?? null);
        self::assertTrue($config['canArrange']);
        self::assertTrue($config['hasSavedLayout']);
        self::assertStringContainsString('/records-list-types/canvas-layout/save', $this->asString($config['saveUrl'] ?? null));
        self::assertStringContainsString('token=', $this->asString($config['saveUrl'] ?? null));
        self::assertStringContainsString('/records-list-types/canvas-layout/reset', $this->asString($config['resetUrl'] ?? null));
        self::assertSame(['tt_content:' . $visibleUid => [128, 256]], $config['positions']);

        $noVisibleHtml = $this->renderList(self::SECOND_STORAGE, ['displayMode' => 'canvas', 'table' => 'tt_content'])->html;
        $noVisibleConfig = $this->asAssoc($this->extractCanvasPayload($noVisibleHtml)['config'] ?? null);
        self::assertTrue($noVisibleConfig['hasSavedLayout']);
        self::assertStringContainsString('"positions":{}', $this->extractRawScriptContent($noVisibleHtml, '#canvas-config'));

        $this->setPageTsConfig(self::STORAGE, self::CANVAS_FIXTURE_TSCONFIG . "\nmod.web_list.canvasView.persistLayout = 0");
        $disabledHtml = $this->renderList(self::STORAGE, ['displayMode' => 'canvas'])->html;
        $disabledConfig = $this->asAssoc($this->extractCanvasPayload($disabledHtml)['config'] ?? null);
        self::assertFalse($disabledConfig['canArrange']);
        self::assertFalse($disabledConfig['hasSavedLayout']);
        self::assertSame('', $disabledConfig['saveUrl']);
        self::assertSame('', $disabledConfig['resetUrl']);
        self::assertStringContainsString('"positions":{}', $this->extractRawScriptContent($disabledHtml, '#canvas-config'));
    }

    #[Test]
    public function workspaceCardAndPageVersionIdentityKeyByLiveUidAndRejectForeignWorkspaces(): void
    {
        $this->setPageTsConfig(self::STORAGE, self::CANVAS_FIXTURE_TSCONFIG);
        $this->setPageTsConfig(self::SECOND_STORAGE, self::CANVAS_FIXTURE_TSCONFIG);
        $repository = $this->get(CanvasLayoutRepository::class);

        // 1. Live cards moved/modified in workspace keep their live-keyed positions on SECOND_STORAGE.
        $liveModifiedUid = $this->add('tt_content', 'modified', ['header' => 'Live Original', 'CType' => 'text'], self::SECOND_STORAGE);
        $liveMovedUid = $this->add('tt_content', 'moved', ['header' => 'Live Moved', 'CType' => 'text'], self::STORAGE);
        self::assertSame(200, $this->callSave([
            'pageId' => self::SECOND_STORAGE,
            'scope' => '*',
            'positions' => ['tt_content:' . $liveModifiedUid => [160, 240], 'tt_content:' . $liveMovedUid => [480, 120]],
        ])['status']);

        // 2. Create page versions of STORAGE in WS2 and WS1, plus a content card on STORAGE.
        $wsCardUid = $this->add('tt_content', 'wsCard', ['header' => 'Workspace Card', 'CType' => 'text'], self::STORAGE);
        $this->switchWorkspace(self::OTHER_WORKSPACE);
        $this->modifyRecord('pages', self::STORAGE, ['title' => 'Storage in WS2']);
        $ws2Rows = $this->rawRows('pages', 't3ver_oid = ' . self::STORAGE . ' AND t3ver_wsid = ' . self::OTHER_WORKSPACE);
        self::assertCount(1, $ws2Rows);
        $ws2VersionUid = (int)$ws2Rows[0]['uid'];

        $this->switchWorkspace(self::WORKSPACE);
        $this->modifyRecord('tt_content', $liveModifiedUid, ['header' => 'Modified In Workspace']);
        $this->moveRecord('tt_content', $liveMovedUid, self::SECOND_STORAGE);
        $this->modifyRecord('pages', self::STORAGE, ['title' => 'Storage in WS1']);
        $ws1Rows = $this->rawRows('pages', 't3ver_oid = ' . self::STORAGE . ' AND t3ver_wsid = ' . self::WORKSPACE);
        self::assertCount(1, $ws1Rows);
        $ws1VersionUid = (int)$ws1Rows[0]['uid'];

        $wsCardConfig = $this->asAssoc($this->extractCanvasPayload($this->renderList(self::SECOND_STORAGE, ['displayMode' => 'canvas'])->html)['config'] ?? null);
        self::assertTrue($wsCardConfig['hasSavedLayout']);
        $wsCardPositions = $this->asAssoc($wsCardConfig['positions'] ?? null);
        self::assertCount(2, $wsCardPositions);
        self::assertSame([160, 240], $wsCardPositions['tt_content:' . $liveModifiedUid] ?? null);
        self::assertSame([480, 120], $wsCardPositions['tt_content:' . $liveMovedUid] ?? null);

        // 3. In LIVE, page version UIDs from any workspace are rejected (403) and never render Canvas.
        $this->switchWorkspace(self::LIVE);
        foreach ([self::EDITOR, self::ADMIN] as $userId) {
            $this->logIn($userId);
            $this->switchWorkspace(self::LIVE);
            foreach ([$ws2VersionUid, $ws1VersionUid] as $foreignVersionUid) {
                $this->assertErrorResponse($this->callSave(['pageId' => $foreignVersionUid, 'scope' => '*', 'positions' => ['tt_content:1' => [10, 20]]]), 403);
                $this->assertErrorResponse($this->callReset(['pageId' => $foreignVersionUid, 'scope' => '*']), 403);
                self::assertFalse($repository->load($userId, $foreignVersionUid, '*')['hasSavedLayout']);
            }
        }
        self::assertNull(
            \Dom\HTMLDocument::createFromString($this->renderList($ws1VersionUid, ['displayMode' => 'canvas'])->html, LIBXML_NOERROR)->querySelector('#canvas-payload'),
        );

        // 4. In WS1, WS2's version is rejected; WS1's own version canonicalizes to live STORAGE across save, render & reset.
        $this->logIn(self::EDITOR);
        $this->switchWorkspace(self::WORKSPACE);
        $this->assertErrorResponse($this->callSave(['pageId' => $ws2VersionUid, 'scope' => '*', 'positions' => ['tt_content:1' => [10, 20]]]), 403);
        $this->assertErrorResponse($this->callReset(['pageId' => $ws2VersionUid, 'scope' => '*']), 403);
        self::assertNull(
            \Dom\HTMLDocument::createFromString($this->renderList($ws2VersionUid, ['displayMode' => 'canvas'])->html, LIBXML_NOERROR)->querySelector('#canvas-payload'),
        );

        self::assertSame(200, $this->callSave(['pageId' => $ws1VersionUid, 'scope' => '*', 'positions' => ['tt_content:' . $wsCardUid => [120, 240]]])['status']);
        self::assertFalse($repository->load(self::EDITOR, $ws1VersionUid, '*')['hasSavedLayout']);
        self::assertSame(['tt_content:' . $wsCardUid => [120, 240]], $repository->load(self::EDITOR, self::STORAGE, '*')['positions']);

        $reloadedConfig = $this->asAssoc($this->extractCanvasPayload($this->renderList($ws1VersionUid, ['displayMode' => 'canvas'])->html)['config'] ?? null);
        self::assertSame(self::STORAGE, $reloadedConfig['pageId']);
        self::assertTrue($reloadedConfig['canArrange']);
        self::assertTrue($reloadedConfig['hasSavedLayout']);
        self::assertSame([120, 240], $this->asAssoc($reloadedConfig['positions'] ?? null)['tt_content:' . $wsCardUid] ?? null);

        self::assertSame(200, $this->callReset(['pageId' => $ws1VersionUid, 'scope' => '*'])['status']);
        self::assertFalse($repository->load(self::EDITOR, self::STORAGE, '*')['hasSavedLayout']);
    }

    #[Test]
    public function missingTableDegradesCleanlyAndSchemaAnalyzerCreatesTableWithoutDrift(): void
    {
        $this->setPageTsConfig(self::SECOND_STORAGE, self::CANVAS_FIXTURE_TSCONFIG);
        $this->add('tt_content', 'item', ['header' => 'Still Renders', 'CType' => 'text'], self::SECOND_STORAGE);

        $repository = $this->get(CanvasLayoutRepository::class);
        $connection = $this->connection(CanvasLayoutRepository::TABLE_NAME);
        $sqlReader = $this->get(SqlReader::class);
        $schemaMigrator = $this->get(SchemaMigrator::class);
        $statements = $sqlReader->getCreateTableStatementArray($sqlReader->getTablesDefinitionString());

        // Installed table produces zero Database Analyzer suggestions.
        self::assertSame([], $this->layoutSuggestions($schemaMigrator->getUpdateSuggestions($statements, false)));
        self::assertSame([], $this->layoutSuggestions($schemaMigrator->getUpdateSuggestions($statements, true)));

        $connection->executeStatement('DROP TABLE ' . $connection->quoteIdentifier(CanvasLayoutRepository::TABLE_NAME));
        try {
            self::assertFalse($repository->tableExists());

            // Admin sees warning notice; endpoints return 409; editor sees no notice.
            $adminHtml = $this->renderList(self::SECOND_STORAGE, ['displayMode' => 'canvas'])->html;
            $adminPayload = $this->extractCanvasPayload($adminHtml);
            $adminConfig = $this->asAssoc($adminPayload['config'] ?? null);
            self::assertFalse($adminConfig['canArrange']);
            self::assertFalse($adminConfig['hasSavedLayout']);
            self::assertSame('', $adminConfig['saveUrl']);
            self::assertSame('', $adminConfig['resetUrl']);
            self::assertStringContainsString('"positions":{}', $this->extractRawScriptContent($adminHtml, '#canvas-config'));

            $adminNotices = $this->asList($adminPayload['notices'] ?? null);
            self::assertCount(1, $adminNotices);
            self::assertSame('warning', $adminNotices[0]['severity']);
            self::assertNotSame('', $this->asString($adminNotices[0]['text'] ?? null));
            self::assertSame([], $adminNotices[0]['links']);

            $this->assertErrorResponse($this->callSave(['pageId' => self::SECOND_STORAGE, 'scope' => '*', 'positions' => ['tt_content:1' => [10, 20]]]), 409);
            $this->assertErrorResponse($this->callReset(['pageId' => self::SECOND_STORAGE, 'scope' => '*']), 409);

            $this->logIn(self::EDITOR);
            $editorPayload = $this->extractCanvasPayload($this->renderList(self::SECOND_STORAGE, ['displayMode' => 'canvas'])->html);
            self::assertFalse($this->asAssoc($editorPayload['config'] ?? null)['canArrange']);
            self::assertSame([], $editorPayload['notices']);

            // Database Analyzer proposes CREATE TABLE and installs cleanly with zero remaining drift.
            $missingSuggestions = $this->layoutSuggestions($schemaMigrator->getUpdateSuggestions($statements, false));
            self::assertNotSame([], $missingSuggestions);
            self::assertStringContainsStringIgnoringCase('CREATE TABLE', $missingSuggestions[0]);

            $results = $schemaMigrator->install($statements);
            self::assertSame([], array_filter($results, static fn(string $error): bool => $error !== ''));
            self::assertSame([], $this->layoutSuggestions($schemaMigrator->getUpdateSuggestions($statements, false)));
            self::assertSame([], $this->layoutSuggestions($schemaMigrator->getUpdateSuggestions($statements, true)));
        } finally {
            if (!$repository->tableExists()) {
                $schemaMigrator->install($statements);
            }
        }

        self::assertTrue($repository->tableExists());
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{status: int, body: array<string, mixed>, allow: string}
     */
    private function callSave(array $payload, string $method = 'POST'): array
    {
        return $this->callRawSave(json_encode($payload, JSON_THROW_ON_ERROR), $method);
    }

    /**
     * @return array{status: int, body: array<string, mixed>, allow: string}
     */
    private function callRawSave(string $rawBody, string $method = 'POST'): array
    {
        $controller = $this->get(CanvasLayoutController::class);
        self::assertInstanceOf(CanvasLayoutController::class, $controller);

        return $this->decodeResponse(
            $controller->saveAction($this->createJsonRequest('/ajax/records-list-types/canvas-layout/save', $rawBody, $method)),
        );
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{status: int, body: array<string, mixed>, allow: string}
     */
    private function callReset(array $payload, string $method = 'POST'): array
    {
        $controller = $this->get(CanvasLayoutController::class);
        self::assertInstanceOf(CanvasLayoutController::class, $controller);

        return $this->decodeResponse(
            $controller->resetAction(
                $this->createJsonRequest(
                    '/ajax/records-list-types/canvas-layout/reset',
                    json_encode($payload, JSON_THROW_ON_ERROR),
                    $method,
                ),
            ),
        );
    }

    private function createJsonRequest(string $path, string $rawBody, string $method = 'POST'): ServerRequest
    {
        $stream = new Stream('php://temp', 'rw');
        $stream->write($rawBody);
        $stream->rewind();

        return (new ServerRequest(
            'https://example.test/typo3' . $path,
            $method,
            $stream,
            ['Content-Type' => 'application/json'],
        ))->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE);
    }

    /**
     * @return array{status: int, body: array<string, mixed>, allow: string}
     */
    private function decodeResponse(\Psr\Http\Message\ResponseInterface $response): array
    {
        $decoded = json_decode((string)$response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        return [
            'status' => $response->getStatusCode(),
            'body' => $this->asAssoc($decoded),
            'allow' => $response->getHeaderLine('Allow'),
        ];
    }

    /**
     * @param array{status: int, body: array<string, mixed>, allow: string} $response
     */
    private function assertErrorResponse(array $response, int $expectedStatus): void
    {
        self::assertSame($expectedStatus, $response['status']);
        self::assertFalse($response['body']['success'] ?? null);
        self::assertNotSame('', trim($this->asString($response['body']['message'] ?? null)));
    }

    /**
     * @param array<string, array<string, mixed>> $suggestionsByConnection
     * @return list<string>
     */
    private function layoutSuggestions(array $suggestionsByConnection): array
    {
        $matches = [];
        foreach ($suggestionsByConnection as $categories) {
            foreach ($categories as $category => $entries) {
                if ($category === 'tables_count' || !is_array($entries)) {
                    continue;
                }
                foreach ($entries as $sql) {
                    if (is_string($sql) && str_contains(strtolower($sql), CanvasLayoutRepository::TABLE_NAME)) {
                        $matches[] = $sql;
                    }
                }
            }
        }

        return $matches;
    }

    /**
     * @return array<string, mixed>
     */
    private function extractCanvasPayload(string $html): array
    {
        return $this->asAssoc(json_decode($this->extractRawScriptContent($html, '#canvas-payload'), true, 512, JSON_THROW_ON_ERROR));
    }

    private function extractRawScriptContent(string $html, string $selector): string
    {
        $node = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector($selector);
        self::assertNotNull($node, 'Expected fixture element ' . $selector . ' in rendered HTML.');

        return trim((string)$node->textContent);
    }

    /**
     * @return array<string, mixed>
     */
    private function asAssoc(mixed $value): array
    {
        self::assertIsArray($value);
        $result = [];
        foreach ($value as $key => $item) {
            $result[(string)$key] = $item;
        }

        return $result;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function asList(mixed $value): array
    {
        self::assertIsArray($value);
        $result = [];
        foreach ($value as $item) {
            $result[] = $this->asAssoc($item);
        }

        return $result;
    }

    private function asString(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }
}
