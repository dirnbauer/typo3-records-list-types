<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Tests\Functional\Service;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;
use Webconsulting\RecordsListTypes\Service\ThumbnailService;

final class ThumbnailServiceTest extends FunctionalTestCase
{
    protected array $testExtensionsToLoad = [
        'webconsulting/records-list-types',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/Pages.csv');
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/BackendUsers.csv');
        $this->setUpBackendUser(1);
    }

    #[Test]
    public function thumbnailResolutionSkipsHiddenFileReferencesAndUsesFirstVisibleOne(): void
    {
        $fileadminDir = $this->instancePath . '/fileadmin';
        if (!is_dir($fileadminDir)) {
            mkdir($fileadminDir, 0775, true);
        }
        $pngBytes = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',
            true,
        );
        self::assertIsString($pngBytes);

        $hiddenFileUid = $this->insertPngFile($fileadminDir, 'hidden-first.png', $pngBytes);
        $visibleFileUid = $this->insertPngFile($fileadminDir, 'visible-second.png', $pngBytes);

        $contentConn = $this->get(ConnectionPool::class)->getConnectionForTable('tt_content');
        $contentConn->insert('tt_content', [
            'pid' => 1,
            'CType' => 'textpic',
            'header' => 'Thumbnail Test',
            'image' => 2,
        ]);
        $contentUid = (int)$contentConn->lastInsertId();

        $refConn = $this->get(ConnectionPool::class)->getConnectionForTable('sys_file_reference');
        $refConn->insert('sys_file_reference', [
            'pid' => 1,
            'uid_local' => $hiddenFileUid,
            'uid_foreign' => $contentUid,
            'tablenames' => 'tt_content',
            'fieldname' => 'image',
            'sorting_foreign' => 1,
            'hidden' => 1,
        ]);
        $refConn->insert('sys_file_reference', [
            'pid' => 1,
            'uid_local' => $visibleFileUid,
            'uid_foreign' => $contentUid,
            'tablenames' => 'tt_content',
            'fieldname' => 'image',
            'sorting_foreign' => 2,
            'hidden' => 0,
        ]);

        $subject = $this->get(ThumbnailService::class);
        $firstImage = $subject->getFirstImage('tt_content', $contentUid, 'image');
        self::assertNotNull($firstImage);
        self::assertSame('visible-second.png', $firstImage->getName());

        $firstRef = $subject->getFirstFileReference('tt_content', $contentUid, 'image');
        self::assertNotNull($firstRef);
        self::assertSame('visible-second.png', $firstRef->getOriginalFile()->getName());

        $allImages = $subject->getAllImages('tt_content', $contentUid, 'image');
        self::assertCount(1, $allImages);
        self::assertSame('visible-second.png', $allImages[0]->getName());

        // A record whose only file reference is hidden yields no thumbnail.
        $contentConn->insert('tt_content', [
            'pid' => 1,
            'CType' => 'textpic',
            'header' => 'Only Hidden Thumbnail Test',
            'image' => 1,
        ]);
        $hiddenOnlyContentUid = (int)$contentConn->lastInsertId();
        $refConn->insert('sys_file_reference', [
            'pid' => 1,
            'uid_local' => $hiddenFileUid,
            'uid_foreign' => $hiddenOnlyContentUid,
            'tablenames' => 'tt_content',
            'fieldname' => 'image',
            'sorting_foreign' => 1,
            'hidden' => 1,
        ]);

        self::assertNull($subject->getFirstImage('tt_content', $hiddenOnlyContentUid, 'image'));
        self::assertNull($subject->getFirstFileReference('tt_content', $hiddenOnlyContentUid, 'image'));
        self::assertSame([], $subject->getAllImages('tt_content', $hiddenOnlyContentUid, 'image'));
    }

    private function insertPngFile(string $fileadminDir, string $name, string $pngBytes): int
    {
        file_put_contents($fileadminDir . '/' . $name, $pngBytes);
        $identifier = '/' . $name;
        $conn = $this->get(ConnectionPool::class)->getConnectionForTable('sys_file');
        $conn->insert('sys_file', [
            'pid' => 0,
            'storage' => 1,
            'identifier' => $identifier,
            'identifier_hash' => sha1($identifier),
            'folder_hash' => sha1('/'),
            'extension' => 'png',
            'mime_type' => 'image/png',
            'name' => $name,
            'sha1' => sha1($pngBytes),
            'size' => strlen($pngBytes),
        ]);

        return (int)$conn->lastInsertId();
    }
}
