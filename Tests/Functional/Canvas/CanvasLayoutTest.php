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
 * authorisation/validation rejections, workspace position identity, missing
 * table degradation, and Database Analyzer schema compatibility.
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
    public function ajaxRoutesAreRegisteredWithPostMethodAndRecordsModuleAccess(): void
    {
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
    }

    #[Test]
    public function saveMergeAndResetLifecyclePersistsAndClearsArrangements(): void
    {
        $this->setPageTsConfig(self::STORAGE, self::CANVAS_FIXTURE_TSCONFIG);
        $repository = $this->get(CanvasLayoutRepository::class);

        $firstSave = $this->callSave([
            'pageId' => self::STORAGE,
            'scope' => '*',
            'positions' => [
                'tt_content:1' => [10, 20],
                'sys_category:2' => [-40, 80],
            ],
        ]);
        self::assertSame(200, $firstSave['status']);
        self::assertSame(['success' => true], $firstSave['body']);

        // Second save overwrites tt_content:1, keeps sys_category:2, and adds tt_content:3.
        $secondSave = $this->callSave([
            'pageId' => self::STORAGE,
            'scope' => '*',
            'positions' => [
                'tt_content:1' => [300, 400],
                'tt_content:3' => [0, -16],
            ],
        ]);
        self::assertSame(200, $secondSave['status']);
        self::assertSame(['success' => true], $secondSave['body']);

        $loaded = $repository->load(self::ADMIN, self::STORAGE, '*');
        self::assertTrue($loaded['persistent']);
        self::assertTrue($loaded['hasSavedLayout']);
        self::assertSame([
            'sys_category:2' => [-40, 80],
            'tt_content:1' => [300, 400],
            'tt_content:3' => [0, -16],
        ], $loaded['positions']);

        $reset = $this->callReset([
            'pageId' => self::STORAGE,
            'scope' => '*',
        ]);
        self::assertSame(200, $reset['status']);
        self::assertSame(['success' => true], $reset['body']);

        $afterReset = $repository->load(self::ADMIN, self::STORAGE, '*');
        self::assertTrue($afterReset['persistent']);
        self::assertFalse($afterReset['hasSavedLayout']);
        self::assertSame([], $afterReset['positions']);

        // Resetting when no row exists is idempotent.
        $secondReset = $this->callReset([
            'pageId' => self::STORAGE,
            'scope' => '*',
        ]);
        self::assertSame(200, $secondReset['status']);
        self::assertSame(['success' => true], $secondReset['body']);
    }

    #[Test]
    public function arrangementsAreIsolatedPerUserPageAndScope(): void
    {
        $this->setPageTsConfig(self::STORAGE, self::CANVAS_FIXTURE_TSCONFIG);
        $this->setPageTsConfig(self::SECOND_STORAGE, self::CANVAS_FIXTURE_TSCONFIG);
        $repository = $this->get(CanvasLayoutRepository::class);

        self::assertSame(200, $this->callSave([
            'pageId' => self::STORAGE,
            'scope' => '*',
            'positions' => ['tt_content:1' => [10, 10]],
        ])['status']);
        self::assertSame(200, $this->callSave([
            'pageId' => self::STORAGE,
            'scope' => 'tt_content',
            'positions' => ['tt_content:1' => [20, 20]],
        ])['status']);
        self::assertSame(200, $this->callSave([
            'pageId' => self::SECOND_STORAGE,
            'scope' => '*',
            'positions' => ['tt_content:1' => [30, 30]],
        ])['status']);

        $this->logIn(self::EDITOR);
        self::assertSame(200, $this->callSave([
            'pageId' => self::STORAGE,
            'scope' => '*',
            'positions' => ['tt_content:1' => [40, 40]],
        ])['status']);

        self::assertSame(['tt_content:1' => [10, 10]], $repository->load(self::ADMIN, self::STORAGE, '*')['positions']);
        self::assertSame(['tt_content:1' => [20, 20]], $repository->load(self::ADMIN, self::STORAGE, 'tt_content')['positions']);
        self::assertSame(['tt_content:1' => [30, 30]], $repository->load(self::ADMIN, self::SECOND_STORAGE, '*')['positions']);
        self::assertSame(['tt_content:1' => [40, 40]], $repository->load(self::EDITOR, self::STORAGE, '*')['positions']);

        // Resetting the editor's layout leaves all admin layouts untouched.
        self::assertSame(200, $this->callReset([
            'pageId' => self::STORAGE,
            'scope' => '*',
        ])['status']);
        self::assertFalse($repository->load(self::EDITOR, self::STORAGE, '*')['hasSavedLayout']);
        self::assertSame(['tt_content:1' => [10, 10]], $repository->load(self::ADMIN, self::STORAGE, '*')['positions']);
        self::assertSame(['tt_content:1' => [20, 20]], $repository->load(self::ADMIN, self::STORAGE, 'tt_content')['positions']);
    }

    #[Test]
    public function mergeSaveCapsStoredEntriesAtTwoThousandAndEvictsOldestUntouchedFirst(): void
    {
        $this->setPageTsConfig(self::STORAGE, self::CANVAS_FIXTURE_TSCONFIG);
        $repository = $this->get(CanvasLayoutRepository::class);

        // Fill up to exactly 2 000 stored entries across 5 valid batches of 400.
        for ($batch = 0; $batch < 5; $batch++) {
            $positions = [];
            for ($i = 1; $i <= 400; $i++) {
                $uid = $batch * 400 + $i;
                $positions['tt_content:' . $uid] = [$uid, $uid];
            }
            $response = $this->callSave([
                'pageId' => self::STORAGE,
                'scope' => '*',
                'positions' => $positions,
            ]);
            self::assertSame(200, $response['status']);
        }

        // Refresh the oldest entry (tt_content:1) and add 10 new entries.
        $overflowBatch = ['tt_content:1' => [999, 999]];
        for ($uid = 2001; $uid <= 2010; $uid++) {
            $overflowBatch['tt_content:' . $uid] = [$uid, -$uid];
        }
        $overflowResponse = $this->callSave([
            'pageId' => self::STORAGE,
            'scope' => '*',
            'positions' => $overflowBatch,
        ]);
        self::assertSame(200, $overflowResponse['status']);

        $loaded = $repository->load(self::ADMIN, self::STORAGE, '*');
        self::assertCount(CanvasLayoutRepository::MAX_STORED_POSITIONS, $loaded['positions']);
        // Refreshed entry survived; the 10 oldest untouched entries (2..11) were dropped.
        self::assertSame([999, 999], $loaded['positions']['tt_content:1'] ?? null);
        self::assertArrayNotHasKey('tt_content:2', $loaded['positions']);
        self::assertArrayNotHasKey('tt_content:11', $loaded['positions']);
        self::assertSame([12, 12], $loaded['positions']['tt_content:12'] ?? null);
        self::assertSame([2010, -2010], $loaded['positions']['tt_content:2010'] ?? null);
    }

    #[Test]
    public function saveAndResetRejectUnauthorizedRequestsWithExpectedStatusCodes(): void
    {
        $this->setPageTsConfig(self::STORAGE, self::CANVAS_FIXTURE_TSCONFIG);
        $this->setPageTsConfig(self::RESTRICTED_STORAGE, self::CANVAS_FIXTURE_TSCONFIG);
        $this->setPageTsConfig(self::SECOND_STORAGE, self::CANVAS_FIXTURE_TSCONFIG . "\nmod.web_list.canvasView.persistLayout = 0");

        // Page outside editor's web mount (mount is page 1) with readable group permissions.
        $outsideMountPageId = 20;
        $this->connection('pages')->insert('pages', [
            'uid' => $outsideMountPageId,
            'pid' => 0,
            'title' => 'Outside Mount',
            'slug' => '/outside',
            'doktype' => 254,
            'is_siteroot' => 0,
            'sorting' => 1024,
            'perms_userid' => 1,
            'perms_groupid' => 1,
            'perms_user' => 31,
            'perms_group' => 31,
            'perms_everybody' => 0,
            'TSconfig' => self::CANVAS_FIXTURE_TSCONFIG,
        ]);

        // Group/user without Records module access.
        $this->connection('be_groups')->insert('be_groups', [
            'uid' => 2,
            'pid' => 0,
            'title' => 'No Records Module',
            'tables_select' => 'pages,tt_content',
            'tables_modify' => 'pages,tt_content',
            'pagetypes_select' => '1,254',
            'non_exclude_fields' => '',
            'db_mountpoints' => '1',
            'workspace_perms' => 1,
            'groupMods' => '',
        ]);
        $this->connection('be_users')->insert('be_users', [
            'uid' => 3,
            'pid' => 0,
            'username' => 'no-module-user',
            'password' => '',
            'admin' => 0,
            'disable' => 0,
            'usergroup' => '2',
            'workspace_perms' => 1,
        ]);

        // Group/user with Records module access but without read access to fe_users.
        $this->connection('be_groups')->insert('be_groups', [
            'uid' => 3,
            'pid' => 0,
            'title' => 'No FeUsers',
            'tables_select' => 'pages,tt_content',
            'tables_modify' => 'pages,tt_content',
            'pagetypes_select' => '1,254',
            'non_exclude_fields' => '',
            'db_mountpoints' => '1',
            'workspace_perms' => 1,
            'groupMods' => 'records',
        ]);
        $this->connection('be_users')->insert('be_users', [
            'uid' => 4,
            'pid' => 0,
            'username' => 'limited-tables-user',
            'password' => '',
            'admin' => 0,
            'disable' => 0,
            'usergroup' => '3',
            'workspace_perms' => 1,
        ]);

        $validSave = ['pageId' => self::STORAGE, 'scope' => '*', 'positions' => ['tt_content:1' => [10, 20]]];
        $validReset = ['pageId' => self::STORAGE, 'scope' => '*'];

        // 1. Wrong HTTP method (GET) -> 405 with Allow: POST.
        $wrongMethodSave = $this->callSave($validSave, 'GET');
        $this->assertErrorResponse($wrongMethodSave, 405);
        self::assertSame('POST', $wrongMethodSave['allow']);
        $wrongMethodReset = $this->callReset($validReset, 'GET');
        $this->assertErrorResponse($wrongMethodReset, 405);
        self::assertSame('POST', $wrongMethodReset['allow']);

        // 2. Not logged in -> 401.
        $previousUser = $GLOBALS['BE_USER'] ?? null;
        unset($GLOBALS['BE_USER']);
        try {
            $this->assertErrorResponse($this->callSave($validSave), 401);
            $this->assertErrorResponse($this->callReset($validReset), 401);
        } finally {
            $GLOBALS['BE_USER'] = $previousUser;
        }

        // 3. Logged in without Records module access -> 403.
        $this->logIn(3);
        $this->assertErrorResponse($this->callSave($validSave), 403);
        $this->assertErrorResponse($this->callReset($validReset), 403);

        // 4. Unreadable page -> 403 (positive control: STORAGE is readable for editor).
        $this->logIn(self::EDITOR);
        self::assertSame(200, $this->callSave($validSave)['status']);
        $this->assertErrorResponse($this->callSave([
            'pageId' => self::RESTRICTED_STORAGE,
            'scope' => '*',
            'positions' => ['tt_content:1' => [10, 20]],
        ]), 403);
        $this->assertErrorResponse($this->callReset([
            'pageId' => self::RESTRICTED_STORAGE,
            'scope' => '*',
        ]), 403);

        // 5. Page outside web mounts -> 403 for editor, 200 for admin.
        $this->assertErrorResponse($this->callSave([
            'pageId' => $outsideMountPageId,
            'scope' => '*',
            'positions' => ['tt_content:1' => [10, 20]],
        ]), 403);
        $this->assertErrorResponse($this->callReset([
            'pageId' => $outsideMountPageId,
            'scope' => '*',
        ]), 403);
        $this->logIn(self::ADMIN);
        self::assertSame(200, $this->callSave([
            'pageId' => $outsideMountPageId,
            'scope' => '*',
            'positions' => ['tt_content:1' => [10, 20]],
        ])['status']);

        // 6. Page 0 -> 403 for editor, 200 for admin when canvas is enabled on page 0.
        $this->connection('be_users')->update(
            'be_users',
            ['TSconfig' => 'page.mod.web_list.viewMode.allowed := addToList(canvas)'],
            ['uid' => self::EDITOR],
        );
        $this->logIn(self::EDITOR);
        $this->get(CacheManager::class)->getCache('runtime')->flush();
        $this->assertErrorResponse($this->callSave([
            'pageId' => 0,
            'scope' => '*',
            'positions' => ['pages:1' => [10, 20]],
        ]), 403);
        $this->assertErrorResponse($this->callReset([
            'pageId' => 0,
            'scope' => '*',
        ]), 403);

        $this->connection('be_users')->update(
            'be_users',
            ['TSconfig' => 'page.mod.web_list.viewMode.allowed := addToList(canvas)'],
            ['uid' => self::ADMIN],
        );
        $this->logIn(self::ADMIN);
        $this->get(CacheManager::class)->getCache('runtime')->flush();
        self::assertSame(200, $this->callSave([
            'pageId' => 0,
            'scope' => '*',
            'positions' => ['pages:1' => [10, 20]],
        ])['status']);
        self::assertSame(200, $this->callReset([
            'pageId' => 0,
            'scope' => '*',
        ])['status']);

        // Reset admin User TSconfig so ROOT_PAGE/SUB_STORAGE does not inherit canvas.
        $this->connection('be_users')->update('be_users', ['TSconfig' => ''], ['uid' => self::ADMIN]);
        $this->logIn(self::ADMIN);
        $this->get(CacheManager::class)->getCache('runtime')->flush();

        // 7. Canvas view not allowed on the page (ROOT_PAGE has default allowed list without canvas) -> 403.
        $this->assertErrorResponse($this->callSave([
            'pageId' => self::ROOT_PAGE,
            'scope' => '*',
            'positions' => ['tt_content:1' => [10, 20]],
        ]), 403);
        $this->assertErrorResponse($this->callReset([
            'pageId' => self::ROOT_PAGE,
            'scope' => '*',
        ]), 403);

        // 8. persistLayout = 0 on SECOND_STORAGE -> 403.
        $this->assertErrorResponse($this->callSave([
            'pageId' => self::SECOND_STORAGE,
            'scope' => '*',
            'positions' => ['tt_content:1' => [10, 20]],
        ]), 403);
        $this->assertErrorResponse($this->callReset([
            'pageId' => self::SECOND_STORAGE,
            'scope' => '*',
        ]), 403);

        // 9. Table the user may not read (fe_users / admin-only be_users) -> 403.
        // Grant user 4 read access to ROOT_PAGE and STORAGE and verify tt_content succeeds first.
        $this->connection('pages')->update('pages', ['perms_everybody' => 31], ['uid' => self::ROOT_PAGE]);
        $this->connection('pages')->update('pages', ['perms_everybody' => 31], ['uid' => self::STORAGE]);
        $this->logIn(4);
        self::assertSame(200, $this->callSave([
            'pageId' => self::STORAGE,
            'scope' => 'tt_content',
            'positions' => ['tt_content:1' => [10, 20]],
        ])['status']);
        $this->assertErrorResponse($this->callSave([
            'pageId' => self::STORAGE,
            'scope' => 'fe_users',
            'positions' => ['fe_users:1' => [10, 20]],
        ]), 403);
        $this->assertErrorResponse($this->callReset([
            'pageId' => self::STORAGE,
            'scope' => 'fe_users',
        ]), 403);
        $this->assertErrorResponse($this->callSave([
            'pageId' => self::STORAGE,
            'scope' => 'be_users',
            'positions' => ['be_users:1' => [10, 20]],
        ]), 403);
    }

    #[Test]
    public function saveAndResetRejectInvalidPayloadsWithoutMutatingStoredLayout(): void
    {
        $this->setPageTsConfig(self::STORAGE, self::CANVAS_FIXTURE_TSCONFIG);
        $repository = $this->get(CanvasLayoutRepository::class);

        self::assertSame(200, $this->callSave([
            'pageId' => self::STORAGE,
            'scope' => '*',
            'positions' => ['tt_content:1' => [10, 20]],
        ])['status']);

        // Unknown table in scope responds with 403 (indistinguishable from an unreadable existing table).
        $this->assertErrorResponse($this->callSave([
            'pageId' => self::STORAGE,
            'scope' => 'tx_unknown_table',
            'positions' => [],
        ]), 403);
        $this->assertErrorResponse($this->callReset([
            'pageId' => self::STORAGE,
            'scope' => 'tx_unknown_table',
        ]), 403);

        // Syntactically invalid scope still yields 400.
        $this->assertErrorResponse($this->callSave([
            'pageId' => self::STORAGE,
            'scope' => 'TT_CONTENT',
            'positions' => [],
        ]), 400);
        $this->assertErrorResponse($this->callReset([
            'pageId' => self::STORAGE,
            'scope' => 'TT_CONTENT',
        ]), 400);

        // Malformed JSON and invalid top-level/required fields.
        $this->assertErrorResponse($this->callRawSave('{invalid json'), 400);
        $this->assertErrorResponse($this->callRawSave('[]'), 400);
        $this->assertErrorResponse($this->callRawSave('{"pageId":-1,"scope":"*","positions":{}}'), 400);
        $this->assertErrorResponse($this->callRawSave('{"pageId":"10","scope":"*","positions":{}}'), 400);
        $this->assertErrorResponse($this->callRawSave('{"pageId":10,"scope":"*","positions":[]}'), 400);
        $this->assertErrorResponse($this->callRawSave('{"pageId":10,"scope":"*"}'), 400);

        // Key of another table in a table scope.
        $this->assertErrorResponse($this->callSave([
            'pageId' => self::STORAGE,
            'scope' => 'tt_content',
            'positions' => ['sys_category:1' => [10, 20]],
        ]), 400);

        // Malformed keys, unknown TCA table in key, non-integer or out-of-range coordinates.
        $invalidPositionBodies = [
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
            // Mixed valid + invalid entry must reject the entire request.
            '{"pageId":10,"scope":"*","positions":{"tt_content:1":[99,99],"tt_content:2":[100001,0]}}',
        ];
        foreach ($invalidPositionBodies as $rawBody) {
            $this->assertErrorResponse($this->callRawSave($rawBody), 400);
        }

        // More than 500 positions in one request.
        $tooMany = [];
        for ($i = 1; $i <= CanvasLayoutValidator::MAX_POSITIONS_PER_REQUEST + 1; $i++) {
            $tooMany['tt_content:' . $i] = [$i, $i];
        }
        $tooManyResponse = $this->callSave([
            'pageId' => self::STORAGE,
            'scope' => '*',
            'positions' => $tooMany,
        ]);
        $this->assertErrorResponse($tooManyResponse, 400);
        self::assertStringContainsString('500', $this->asString($tooManyResponse['body']['message'] ?? null));

        // None of the invalid requests mutated the existing stored arrangement.
        self::assertSame(
            ['tt_content:1' => [10, 20]],
            $repository->load(self::ADMIN, self::STORAGE, '*')['positions'],
        );
    }

    #[Test]
    public function saveStopsReadingOversizedBodyAndAcceptsFullFiveHundredEntryBatch(): void
    {
        $this->setPageTsConfig(self::STORAGE, self::CANVAS_FIXTURE_TSCONFIG);
        $controller = $this->get(CanvasLayoutController::class);
        self::assertInstanceOf(CanvasLayoutController::class, $controller);

        // 1. A full 500-position payload with long table names and max-width values fits within the 64 KiB body limit.
        $fullBatch = [];
        for ($i = 1; $i <= CanvasLayoutValidator::MAX_POSITIONS_PER_REQUEST; $i++) {
            $fullBatch[self::ITEM_TABLE . ':' . (1_000_000_000 + $i)] = [-100_000, 100_000];
        }
        $fullBatchBody = json_encode([
            'pageId' => self::STORAGE,
            'scope' => '*',
            'positions' => $fullBatch,
        ], JSON_THROW_ON_ERROR);
        self::assertLessThan(65_536, strlen($fullBatchBody));
        self::assertSame(200, $this->callRawSave($fullBatchBody)['status']);

        // 2. An oversized streaming body (> 64 KiB) with unknown size is rejected before reading the full stream.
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

        $oversizedRequest = (new ServerRequest(
            'https://example.test/typo3/ajax/records-list-types/canvas-layout/save',
            'POST',
            $spyStream,
            ['Content-Type' => 'application/json'],
        ))->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE);

        $response = $this->decodeResponse($controller->saveAction($oversizedRequest));
        $this->assertErrorResponse($response, 413);
        self::assertLessThanOrEqual(65_537, $spyStream->bytesRead, 'Controller must stop reading the body stream once the byte limit is exceeded.');
    }

    #[Test]
    public function repositoryLoadSanitizesMalformedKeysOutOfRangeCoordinatesAndOverCapRows(): void
    {
        $repository = $this->get(CanvasLayoutRepository::class);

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

        $this->connection(CanvasLayoutRepository::TABLE_NAME)->insert(CanvasLayoutRepository::TABLE_NAME, [
            'be_user' => self::ADMIN,
            'page_uid' => self::STORAGE,
            'scope' => '*',
            'layout' => json_encode($corrupted, JSON_THROW_ON_ERROR),
            'tstamp' => time(),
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
        // 2050 valid entries (10..2059): oldest 50 (10..59) dropped, newest 2000 (60..2059) kept.
        self::assertArrayNotHasKey('tt_content:10', $loaded['positions']);
        self::assertArrayNotHasKey('tt_content:59', $loaded['positions']);
        self::assertSame([60, -60], $loaded['positions']['tt_content:60'] ?? null);
        self::assertSame([2059, -2059], $loaded['positions']['tt_content:2059'] ?? null);
    }

    #[Test]
    public function repositoryLoadAccepts2000MaxLengthEntriesAndRefusesOversizedJsonBeforeDecoding(): void
    {
        $repository = $this->get(CanvasLayoutRepository::class);
        $connection = $this->connection(CanvasLayoutRepository::TABLE_NAME);

        // 1. 2 000 valid entries of maximal length (64-char table, 10-digit uid, -100000 coords)
        //    must fit below the byte ceiling and decode completely (exact compact size: 192 001 bytes).
        $maxTable = str_repeat('a', CanvasLayoutValidator::MAX_SCOPE_LENGTH);
        $maxEntries = [];
        for ($i = 0; $i < CanvasLayoutRepository::MAX_STORED_POSITIONS; $i++) {
            $uid = CanvasLayoutValidator::MAX_UID - $i;
            $maxEntries[$maxTable . ':' . $uid] = [
                CanvasLayoutValidator::MIN_COORDINATE,
                CanvasLayoutValidator::MIN_COORDINATE,
            ];
        }
        $maxValidJson = json_encode($maxEntries, JSON_THROW_ON_ERROR);
        self::assertSame(192_001, strlen($maxValidJson));
        self::assertLessThanOrEqual(CanvasLayoutRepository::MAX_STORED_JSON_BYTES, strlen($maxValidJson));

        $connection->insert(CanvasLayoutRepository::TABLE_NAME, [
            'be_user' => self::ADMIN,
            'page_uid' => self::STORAGE,
            'scope' => '*',
            'layout' => $maxValidJson,
            'tstamp' => time(),
        ]);

        $loadedMax = $repository->load(self::ADMIN, self::STORAGE, '*');
        self::assertTrue($loadedMax['persistent']);
        self::assertTrue($loadedMax['hasSavedLayout']);
        self::assertCount(CanvasLayoutRepository::MAX_STORED_POSITIONS, $loadedMax['positions']);
        self::assertSame(
            [CanvasLayoutValidator::MIN_COORDINATE, CanvasLayoutValidator::MIN_COORDINATE],
            $loadedMax['positions'][$maxTable . ':' . CanvasLayoutValidator::MAX_UID] ?? null,
        );

        // 2. Exact byte ceiling is accepted; 1 byte over the ceiling is refused before decoding.
        $baseJson = '{"tt_content:1":[10,20]}';
        $atLimitJson = $baseJson . str_repeat(' ', CanvasLayoutRepository::MAX_STORED_JSON_BYTES - strlen($baseJson));
        self::assertSame(CanvasLayoutRepository::MAX_STORED_JSON_BYTES, strlen($atLimitJson));
        $connection->update(
            CanvasLayoutRepository::TABLE_NAME,
            ['layout' => $atLimitJson],
            ['be_user' => self::ADMIN, 'page_uid' => self::STORAGE, 'scope' => '*'],
        );
        self::assertSame(['tt_content:1' => [10, 20]], $repository->load(self::ADMIN, self::STORAGE, '*')['positions']);

        $oneByteOverJson = $atLimitJson . ' ';
        self::assertSame(CanvasLayoutRepository::MAX_STORED_JSON_BYTES + 1, strlen($oneByteOverJson));
        $connection->update(
            CanvasLayoutRepository::TABLE_NAME,
            ['layout' => $oneByteOverJson],
            ['be_user' => self::ADMIN, 'page_uid' => self::STORAGE, 'scope' => '*'],
        );
        self::assertSame([], $repository->load(self::ADMIN, self::STORAGE, '*')['positions']);

        // 3. An oversized stored JSON row with > 2 000 entries is refused before decoding.
        $oversizedEntries = ['tt_content:1' => [10, 20]];
        for ($i = 0; $i < 3_200; $i++) {
            $uid = CanvasLayoutValidator::MAX_UID - $i;
            $oversizedEntries[$maxTable . ':' . $uid] = [
                CanvasLayoutValidator::MIN_COORDINATE,
                CanvasLayoutValidator::MIN_COORDINATE,
            ];
        }
        $oversizedJson = json_encode($oversizedEntries, JSON_THROW_ON_ERROR);
        self::assertGreaterThan(CanvasLayoutRepository::MAX_STORED_JSON_BYTES, strlen($oversizedJson));

        $connection->update(
            CanvasLayoutRepository::TABLE_NAME,
            ['layout' => $oversizedJson],
            ['be_user' => self::ADMIN, 'page_uid' => self::STORAGE, 'scope' => '*'],
        );

        $loadedOversized = $repository->load(self::ADMIN, self::STORAGE, '*');
        self::assertTrue($loadedOversized['persistent']);
        self::assertTrue($loadedOversized['hasSavedLayout']);
        self::assertSame([], $loadedOversized['positions']);

        // 4. A subsequent mergeSave cleanly replaces the refused oversized row.
        self::assertTrue($repository->mergeSave(self::ADMIN, self::STORAGE, '*', ['tt_content:42' => [50, 60]]));
        $recovered = $repository->load(self::ADMIN, self::STORAGE, '*');
        self::assertSame(['tt_content:42' => [50, 60]], $recovered['positions']);
    }

    #[Test]
    public function concurrentSaveWithSecondConnectionSucceedsWithoutLosingUpdates(): void
    {
        $this->setPageTsConfig(self::STORAGE, self::CANVAS_FIXTURE_TSCONFIG);
        $repository = $this->get(CanvasLayoutRepository::class);
        $connection = $this->connection(CanvasLayoutRepository::TABLE_NAME);
        $params = $connection->getParams();
        $driver = (string)($params['driver'] ?? '');

        // Seed an existing arrangement row so both connections contend on the same row.
        self::assertSame(200, $this->callSave([
            'pageId' => self::STORAGE,
            'scope' => '*',
            'positions' => ['tt_content:1' => [10, 10]],
        ])['status']);

        $isSqlite = $driver === 'pdo_sqlite';
        $phases = $isSqlite
            ? [
                // 1. Default busy_timeout: BEGIN IMMEDIATE acquires the write lock before reading instead of deadlocking.
                ['busyTimeout' => null, 'childLayout' => '{"tt_content:1":[100,100]}', 'parentCard' => 'tt_content:2', 'parentPos' => [200, 200], 'expected' => ['tt_content:1' => [100, 100], 'tt_content:2' => [200, 200]]],
                // 2. busy_timeout = 0: bounded retry loop recovers cleanly from SQLITE_BUSY / LockWaitTimeoutException.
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
                'driver' => $driver,
                'path' => (string)($params['path'] ?? ''),
                'host' => (string)($params['host'] ?? '127.0.0.1'),
                'port' => (int)($params['port'] ?? 0),
                'user' => (string)($params['user'] ?? ''),
                'password' => (string)($params['password'] ?? ''),
                'dbname' => (string)($params['dbname'] ?? ''),
                'table' => CanvasLayoutRepository::TABLE_NAME,
                'beUser' => self::ADMIN,
                'pageUid' => self::STORAGE,
                'scope' => '*',
                'layout' => $phase['childLayout'],
                'holdMicros' => 150_000,
            ];

            $descriptors = [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ];
            $process = proc_open([PHP_BINARY, '-r', $childScript], $descriptors, $pipes);
            self::assertIsResource($process);

            try {
                fwrite($pipes[0], json_encode($childConfig, JSON_THROW_ON_ERROR));
                fclose($pipes[0]);

                $readyLine = fgets($pipes[1]);
                if ($readyLine !== "LOCKED\n") {
                    self::fail('Child connection failed to acquire lock: ' . (string)stream_get_contents($pipes[2]));
                }

                // While the second connection holds the write lock, save a different card position through the endpoint.
                $response = $this->callSave([
                    'pageId' => self::STORAGE,
                    'scope' => '*',
                    'positions' => [$phase['parentCard'] => $phase['parentPos']],
                ]);
                self::assertSame(200, $response['status'], 'Concurrent save must not fail with HTTP 500: ' . json_encode($response['body']));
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

            // Both connections' writes must be present.
            $loaded = $repository->load(self::ADMIN, self::STORAGE, '*');
            self::assertSame($phase['expected'], $loaded['positions']);
        }
    }

    #[Test]
    public function renderedCanvasConfigExposesOnlyVisibleCardPositionsHasSavedLayoutUrlsAndCanArrange(): void
    {
        $this->setPageTsConfig(self::STORAGE, self::CANVAS_FIXTURE_TSCONFIG);
        $this->setPageTsConfig(self::SECOND_STORAGE, self::CANVAS_FIXTURE_TSCONFIG);

        // Editor who cannot see fe_users.
        $this->connection('be_groups')->insert('be_groups', [
            'uid' => 4,
            'pid' => 0,
            'title' => 'Canvas Restricted Editor',
            'tables_select' => 'pages,tt_content',
            'tables_modify' => 'pages,tt_content',
            'pagetypes_select' => '1,254',
            'non_exclude_fields' => '',
            'db_mountpoints' => '1',
            'workspace_perms' => 1,
            'groupMods' => 'records',
        ]);
        $this->connection('be_users')->insert('be_users', [
            'uid' => 5,
            'pid' => 0,
            'username' => 'canvas-limited-editor',
            'password' => '',
            'admin' => 0,
            'disable' => 0,
            'usergroup' => '4',
            'workspace_perms' => 1,
        ]);

        // Allow group 4 (user 5) to access STORAGE and SECOND_STORAGE while still denying fe_users.
        $this->connection('pages')->update('pages', ['perms_everybody' => 31], ['uid' => self::STORAGE]);
        $this->connection('pages')->update('pages', ['perms_everybody' => 31], ['uid' => self::SECOND_STORAGE]);
        $this->connection('pages')->update('pages', ['perms_everybody' => 31], ['uid' => self::ROOT_PAGE]);

        $visibleUid = $this->add('tt_content', 'visible', ['header' => 'Visible Card', 'CType' => 'text'], self::STORAGE);
        $otherPageUid = $this->add('tt_content', 'otherPage', ['header' => 'Other Page Card', 'CType' => 'text'], self::SECOND_STORAGE);
        $deletedUid = $this->add('tt_content', 'deleted', ['header' => 'Deleted Card', 'CType' => 'text'], self::STORAGE);
        $this->deleteRecord('tt_content', $deletedUid);
        $unreadableTableUid = $this->add('fe_users', 'hiddenFromEditor', ['username' => 'secret', 'name' => 'Secret'], self::STORAGE);

        // Store positions for all four cards under the limited editor's row.
        $repository = $this->get(CanvasLayoutRepository::class);
        $repository->mergeSave(5, self::STORAGE, '*', [
            'tt_content:' . $visibleUid => [128, 256],
            'tt_content:' . $otherPageUid => [10, 10],
            'tt_content:' . $deletedUid => [20, 20],
            'fe_users:' . $unreadableTableUid => [30, 30],
        ]);

        // Also store a row on SECOND_STORAGE whose cards are not on the canvas at all.
        $repository->mergeSave(5, self::SECOND_STORAGE, 'tt_content', [
            'tt_content:999999' => [64, 64],
        ]);

        $this->logIn(5);

        $rendered = $this->renderList(self::STORAGE, ['displayMode' => 'canvas']);
        $config = $this->asAssoc($this->extractCanvasPayload($rendered->html)['config'] ?? null);

        self::assertTrue($config['canArrange']);
        self::assertTrue($config['hasSavedLayout']);
        $saveUrl = $this->asString($config['saveUrl'] ?? null);
        $resetUrl = $this->asString($config['resetUrl'] ?? null);
        self::assertStringContainsString('/records-list-types/canvas-layout/save', $saveUrl);
        self::assertStringContainsString('token=', $saveUrl);
        self::assertStringContainsString('/records-list-types/canvas-layout/reset', $resetUrl);
        self::assertStringContainsString('token=', $resetUrl);
        self::assertSame(['tt_content:' . $visibleUid => [128, 256]], $config['positions']);

        // When a row exists but none of its cards is on the canvas, hasSavedLayout stays true and positions is {}.
        $noVisibleMatchHtml = $this->renderList(self::SECOND_STORAGE, [
            'displayMode' => 'canvas',
            'table' => 'tt_content',
        ])->html;
        $rawNoVisibleConfig = $this->extractRawScriptContent($noVisibleMatchHtml, '#canvas-config');
        $noVisibleConfig = $this->asAssoc($this->extractCanvasPayload($noVisibleMatchHtml)['config'] ?? null);
        self::assertTrue($noVisibleConfig['hasSavedLayout']);
        self::assertStringContainsString('"positions":{}', $rawNoVisibleConfig);

        // When persistLayout is off, canArrange/hasSavedLayout are false and URLs/positions are empty.
        $this->setPageTsConfig(
            self::STORAGE,
            self::CANVAS_FIXTURE_TSCONFIG . "\nmod.web_list.canvasView.persistLayout = 0",
        );
        $disabledHtml = $this->renderList(self::STORAGE, ['displayMode' => 'canvas'])->html;
        $rawDisabledConfig = $this->extractRawScriptContent($disabledHtml, '#canvas-config');
        $disabledConfig = $this->asAssoc($this->extractCanvasPayload($disabledHtml)['config'] ?? null);
        self::assertFalse($disabledConfig['canArrange']);
        self::assertFalse($disabledConfig['hasSavedLayout']);
        self::assertSame('', $disabledConfig['saveUrl']);
        self::assertSame('', $disabledConfig['resetUrl']);
        self::assertStringContainsString('"positions":{}', $rawDisabledConfig);
    }

    #[Test]
    public function workspaceVersionUsesStoredPositionOfItsLiveRecord(): void
    {
        $this->setPageTsConfig(self::SECOND_STORAGE, self::CANVAS_FIXTURE_TSCONFIG);

        $liveModifiedUid = $this->add('tt_content', 'modified', ['header' => 'Live Original', 'CType' => 'text'], self::SECOND_STORAGE);
        $liveMovedUid = $this->add('tt_content', 'moved', ['header' => 'Live Moved', 'CType' => 'text'], self::STORAGE);

        self::assertSame(200, $this->callSave([
            'pageId' => self::SECOND_STORAGE,
            'scope' => '*',
            'positions' => [
                'tt_content:' . $liveModifiedUid => [160, 240],
                'tt_content:' . $liveMovedUid => [480, 120],
            ],
        ])['status']);

        $this->switchWorkspace(self::WORKSPACE);
        $this->modifyRecord('tt_content', $liveModifiedUid, ['header' => 'Modified In Workspace']);
        $this->moveRecord('tt_content', $liveMovedUid, self::SECOND_STORAGE);

        $payload = $this->extractCanvasPayload(
            $this->renderList(self::SECOND_STORAGE, ['displayMode' => 'canvas'])->html,
        );
        $config = $this->asAssoc($payload['config'] ?? null);

        self::assertTrue($config['hasSavedLayout']);
        $positions = $this->asAssoc($config['positions'] ?? null);
        self::assertCount(2, $positions);
        self::assertSame([160, 240], $positions['tt_content:' . $liveModifiedUid] ?? null);
        self::assertSame([480, 120], $positions['tt_content:' . $liveMovedUid] ?? null);
    }

    #[Test]
    public function saveAndResetRejectOtherWorkspacePageVersionAndKeyByLivePageUid(): void
    {
        $this->setPageTsConfig(self::STORAGE, self::CANVAS_FIXTURE_TSCONFIG);
        $repository = $this->get(CanvasLayoutRepository::class);

        // Modify the readable live page STORAGE in OTHER_WORKSPACE (ws 2) and WORKSPACE (ws 1).
        $this->switchWorkspace(self::OTHER_WORKSPACE);
        $this->modifyRecord('pages', self::STORAGE, ['title' => 'Storage in WS2']);
        $ws2Rows = $this->rawRows('pages', 't3ver_oid = ' . self::STORAGE . ' AND t3ver_wsid = ' . self::OTHER_WORKSPACE);
        self::assertCount(1, $ws2Rows);
        $ws2VersionUid = (int)$ws2Rows[0]['uid'];
        self::assertGreaterThan(0, $ws2VersionUid);
        self::assertNotSame(self::STORAGE, $ws2VersionUid);

        $this->switchWorkspace(self::WORKSPACE);
        $this->modifyRecord('pages', self::STORAGE, ['title' => 'Storage in WS1']);
        $ws1Rows = $this->rawRows('pages', 't3ver_oid = ' . self::STORAGE . ' AND t3ver_wsid = ' . self::WORKSPACE);
        self::assertCount(1, $ws1Rows);
        $ws1VersionUid = (int)$ws1Rows[0]['uid'];
        self::assertGreaterThan(0, $ws1VersionUid);
        self::assertNotSame(self::STORAGE, $ws1VersionUid);

        // 1. In LIVE, passing a page version uid from either workspace must be rejected (403) for editor and admin.
        $this->switchWorkspace(self::LIVE);
        foreach ([self::EDITOR, self::ADMIN] as $userId) {
            $this->logIn($userId);
            $this->switchWorkspace(self::LIVE);
            foreach ([$ws2VersionUid, $ws1VersionUid] as $foreignVersionUid) {
                $this->assertErrorResponse($this->callSave([
                    'pageId' => $foreignVersionUid,
                    'scope' => '*',
                    'positions' => ['tt_content:1' => [10, 20]],
                ]), 403);
                $this->assertErrorResponse($this->callReset([
                    'pageId' => $foreignVersionUid,
                    'scope' => '*',
                ]), 403);
                self::assertFalse($repository->load($userId, $foreignVersionUid, '*')['hasSavedLayout']);
            }
        }

        // 2. In WORKSPACE (1), OTHER_WORKSPACE's page version uid must be rejected (403),
        //    while WORKSPACE's own page version uid maps to and keys by the live page uid (STORAGE).
        $this->logIn(self::EDITOR);
        $this->switchWorkspace(self::WORKSPACE);
        $this->assertErrorResponse($this->callSave([
            'pageId' => $ws2VersionUid,
            'scope' => '*',
            'positions' => ['tt_content:1' => [10, 20]],
        ]), 403);
        $this->assertErrorResponse($this->callReset([
            'pageId' => $ws2VersionUid,
            'scope' => '*',
        ]), 403);
        self::assertFalse($repository->load(self::EDITOR, $ws2VersionUid, '*')['hasSavedLayout']);

        $ownVersionSave = $this->callSave([
            'pageId' => $ws1VersionUid,
            'scope' => '*',
            'positions' => ['tt_content:1' => [55, 66]],
        ]);
        self::assertSame(200, $ownVersionSave['status']);
        self::assertFalse($repository->load(self::EDITOR, $ws1VersionUid, '*')['hasSavedLayout']);
        self::assertSame(
            ['tt_content:1' => [55, 66]],
            $repository->load(self::EDITOR, self::STORAGE, '*')['positions'],
        );

        $ownVersionReset = $this->callReset([
            'pageId' => $ws1VersionUid,
            'scope' => '*',
        ]);
        self::assertSame(200, $ownVersionReset['status']);
        self::assertFalse($repository->load(self::EDITOR, self::STORAGE, '*')['hasSavedLayout']);
    }

    #[Test]
    public function canvasViewLoadsOwnWorkspaceVersionLayoutUnderLivePageIdAndRejectsOtherWorkspaces(): void
    {
        $this->setPageTsConfig(self::STORAGE, self::CANVAS_FIXTURE_TSCONFIG);
        $contentUid = $this->add('tt_content', 'wsCard', ['header' => 'Workspace Card', 'CType' => 'text'], self::STORAGE);

        $this->switchWorkspace(self::OTHER_WORKSPACE);
        $this->modifyRecord('pages', self::STORAGE, ['title' => 'Storage in WS2']);
        $ws2Rows = $this->rawRows('pages', 't3ver_oid = ' . self::STORAGE . ' AND t3ver_wsid = ' . self::OTHER_WORKSPACE);
        self::assertCount(1, $ws2Rows);
        $ws2VersionUid = (int)$ws2Rows[0]['uid'];

        $this->switchWorkspace(self::WORKSPACE);
        $this->modifyRecord('pages', self::STORAGE, ['title' => 'Storage in WS1']);
        $ws1Rows = $this->rawRows('pages', 't3ver_oid = ' . self::STORAGE . ' AND t3ver_wsid = ' . self::WORKSPACE);
        self::assertCount(1, $ws1Rows);
        $ws1VersionUid = (int)$ws1Rows[0]['uid'];

        // Save an arrangement while opened with the user's own workspace page version id.
        $this->logIn(self::EDITOR);
        $this->switchWorkspace(self::WORKSPACE);
        $saveResponse = $this->callSave([
            'pageId' => $ws1VersionUid,
            'scope' => '*',
            'positions' => ['tt_content:' . $contentUid => [120, 240]],
        ]);
        self::assertSame(200, $saveResponse['status']);

        // Reload Canvas opened with the same own-workspace page version id:
        // canvas.config.pageId must be the live page uid (STORAGE), and the saved arrangement must load.
        $reloaded = $this->renderList($ws1VersionUid, ['displayMode' => 'canvas']);
        $payload = $this->extractCanvasPayload($reloaded->html);
        $config = $this->asAssoc($payload['config'] ?? null);
        self::assertSame(self::STORAGE, $config['pageId']);
        self::assertTrue($config['canArrange']);
        self::assertTrue($config['hasSavedLayout']);
        $positions = $this->asAssoc($config['positions'] ?? null);
        self::assertSame([120, 240], $positions['tt_content:' . $contentUid] ?? null);

        // Foreign workspace page version in WS1 and in LIVE must not render Canvas content.
        $ws2InWs1 = $this->renderList($ws2VersionUid, ['displayMode' => 'canvas']);
        self::assertNull(
            \Dom\HTMLDocument::createFromString($ws2InWs1->html, LIBXML_NOERROR)->querySelector('#canvas-payload'),
            'Foreign workspace page version must not render Canvas view in another workspace.',
        );

        $this->switchWorkspace(self::LIVE);
        $ws1InLive = $this->renderList($ws1VersionUid, ['displayMode' => 'canvas']);
        self::assertNull(
            \Dom\HTMLDocument::createFromString($ws1InLive->html, LIBXML_NOERROR)->querySelector('#canvas-payload'),
            'Workspace page version must not render Canvas view in LIVE.',
        );
    }

    #[Test]
    public function unknownAndUnreadableTablesProduceIndistinguishableResponsesInScopeAndCardKeys(): void
    {
        $this->setPageTsConfig(self::STORAGE, self::CANVAS_FIXTURE_TSCONFIG);
        $this->connection('pages')->update('pages', ['perms_everybody' => 31], ['uid' => self::ROOT_PAGE]);
        $this->connection('pages')->update('pages', ['perms_everybody' => 31], ['uid' => self::STORAGE]);

        // Group/user with Records module access, readable tt_content, no access to fe_users or admin-only be_users.
        $this->connection('be_groups')->insert('be_groups', [
            'uid' => 12,
            'pid' => 0,
            'title' => 'Limited Scope Editor',
            'tables_select' => 'pages,tt_content',
            'tables_modify' => 'pages,tt_content',
            'pagetypes_select' => '1,254',
            'non_exclude_fields' => '',
            'db_mountpoints' => '1',
            'workspace_perms' => 1,
            'groupMods' => 'records',
        ]);
        $this->connection('be_users')->insert('be_users', [
            'uid' => 12,
            'pid' => 0,
            'username' => 'limited-scope-editor',
            'password' => '',
            'admin' => 0,
            'disable' => 0,
            'usergroup' => '12',
            'workspace_perms' => 1,
        ]);
        $this->logIn(12);

        // 1. Scope in saveAction: unknown table, unreadable fe_users and admin-only be_users must respond identically.
        $saveUnknownScope = $this->callSave(['pageId' => self::STORAGE, 'scope' => 'tx_unknown_table', 'positions' => []]);
        $saveUnreadableScope = $this->callSave(['pageId' => self::STORAGE, 'scope' => 'fe_users', 'positions' => []]);
        $saveAdminOnlyScope = $this->callSave(['pageId' => self::STORAGE, 'scope' => 'be_users', 'positions' => []]);

        $this->assertErrorResponse($saveUnknownScope, 403);
        self::assertSame($saveUnknownScope, $saveUnreadableScope);
        self::assertSame($saveUnknownScope, $saveAdminOnlyScope);

        // 2. Scope in resetAction: identical responses.
        $resetUnknownScope = $this->callReset(['pageId' => self::STORAGE, 'scope' => 'tx_unknown_table']);
        $resetUnreadableScope = $this->callReset(['pageId' => self::STORAGE, 'scope' => 'fe_users']);
        $resetAdminOnlyScope = $this->callReset(['pageId' => self::STORAGE, 'scope' => 'be_users']);

        $this->assertErrorResponse($resetUnknownScope, 403);
        self::assertSame($resetUnknownScope, $resetUnreadableScope);
        self::assertSame($resetUnknownScope, $resetAdminOnlyScope);

        // 3. Card keys in wildcard scope: unknown table, unreadable fe_users and admin-only be_users must respond identically.
        $keyUnknown = $this->callSave(['pageId' => self::STORAGE, 'scope' => '*', 'positions' => ['tx_unknown_table:1' => [10, 20]]]);
        $keyUnreadable = $this->callSave(['pageId' => self::STORAGE, 'scope' => '*', 'positions' => ['fe_users:1' => [10, 20]]]);
        $keyAdminOnly = $this->callSave(['pageId' => self::STORAGE, 'scope' => '*', 'positions' => ['be_users:1' => [10, 20]]]);

        $this->assertErrorResponse($keyUnknown, 400);
        self::assertSame($keyUnknown, $keyUnreadable);
        self::assertSame($keyUnknown, $keyAdminOnly);

        // Positive control: readable tt_content still works in both scope and wildcard card keys.
        self::assertSame(200, $this->callSave([
            'pageId' => self::STORAGE,
            'scope' => 'tt_content',
            'positions' => ['tt_content:1' => [10, 20]],
        ])['status']);
        self::assertSame(200, $this->callSave([
            'pageId' => self::STORAGE,
            'scope' => '*',
            'positions' => ['tt_content:1' => [30, 40]],
        ])['status']);
    }

    #[Test]
    public function missingTableDegradesCleanlyWithAdminOnlyNoticeAndConflictFromEndpoints(): void
    {
        $this->setPageTsConfig(self::SECOND_STORAGE, self::CANVAS_FIXTURE_TSCONFIG);
        $this->add('tt_content', 'item', ['header' => 'Still Renders', 'CType' => 'text'], self::SECOND_STORAGE);

        $repository = $this->get(CanvasLayoutRepository::class);
        $connection = $this->connection(CanvasLayoutRepository::TABLE_NAME);

        $connection->executeStatement('DROP TABLE ' . $connection->quoteIdentifier(CanvasLayoutRepository::TABLE_NAME));
        try {
            self::assertFalse($repository->tableExists());

            // Admin: module renders, canArrange is false, warning notice is shown.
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

            // Endpoints yield a clean 409 response rather than throwing.
            $this->assertErrorResponse($this->callSave([
                'pageId' => self::SECOND_STORAGE,
                'scope' => '*',
                'positions' => ['tt_content:1' => [10, 20]],
            ]), 409);
            $this->assertErrorResponse($this->callReset([
                'pageId' => self::SECOND_STORAGE,
                'scope' => '*',
            ]), 409);

            // Editor: module renders, canArrange is false, NO notice is shown.
            $this->logIn(self::EDITOR);
            $editorPayload = $this->extractCanvasPayload(
                $this->renderList(self::SECOND_STORAGE, ['displayMode' => 'canvas'])->html,
            );
            $editorConfig = $this->asAssoc($editorPayload['config'] ?? null);
            self::assertFalse($editorConfig['canArrange']);
            self::assertSame([], $editorPayload['notices']);
        } finally {
            $this->restoreLayoutTable();
        }

        self::assertTrue($repository->tableExists());
    }

    #[Test]
    public function schemaAnalyzerCreatesLayoutTableAndDoesNotOfferToAlterOrDropIt(): void
    {
        $sqlReader = $this->get(SqlReader::class);
        $schemaMigrator = $this->get(SchemaMigrator::class);
        $statements = $sqlReader->getCreateTableStatementArray($sqlReader->getTablesDefinitionString());

        // With the table installed, Database Analyzer proposes neither add/change nor drop/rename for it.
        self::assertSame([], $this->layoutSuggestions($schemaMigrator->getUpdateSuggestions($statements, false)));
        self::assertSame([], $this->layoutSuggestions($schemaMigrator->getUpdateSuggestions($statements, true)));

        $connection = $this->connection(CanvasLayoutRepository::TABLE_NAME);
        $connection->executeStatement('DROP TABLE ' . $connection->quoteIdentifier(CanvasLayoutRepository::TABLE_NAME));
        try {
            $missingSuggestions = $this->layoutSuggestions($schemaMigrator->getUpdateSuggestions($statements, false));
            self::assertNotSame([], $missingSuggestions);
            self::assertStringContainsStringIgnoringCase('CREATE TABLE', $missingSuggestions[0]);

            $results = $schemaMigrator->install($statements);
            self::assertSame([], array_filter($results, static fn(string $error): bool => $error !== ''));

            self::assertSame([], $this->layoutSuggestions($schemaMigrator->getUpdateSuggestions($statements, false)));
            self::assertSame([], $this->layoutSuggestions($schemaMigrator->getUpdateSuggestions($statements, true)));
        } finally {
            if (!$this->get(CanvasLayoutRepository::class)->tableExists()) {
                $this->restoreLayoutTable();
            }
        }
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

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

    private function restoreLayoutTable(): void
    {
        $sqlReader = $this->get(SqlReader::class);
        $statements = $sqlReader->getCreateTableStatementArray($sqlReader->getTablesDefinitionString());
        $this->get(SchemaMigrator::class)->install($statements);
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
        $raw = $this->extractRawScriptContent($html, '#canvas-payload');
        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

        return $this->asAssoc($decoded);
    }

    private function extractRawScriptContent(string $html, string $selector): string
    {
        $document = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $node = $document->querySelector($selector);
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
