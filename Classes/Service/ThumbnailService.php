<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListTypes\Service;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\FileInterface;
use TYPO3\CMS\Core\Resource\FileReference;
use TYPO3\CMS\Core\Resource\FileRepository;
use TYPO3\CMS\Core\Resource\ProcessedFile;
use TYPO3\CMS\Core\SingletonInterface;

/**
 * ThumbnailService - Handles image thumbnail resolution and generation.
 *
 * Resolves FAL file references from records and prepares them for
 * display as thumbnails in Grid and Teaser view cards.
 */
final readonly class ThumbnailService implements SingletonInterface
{
    /** Default thumbnail dimensions. */
    private const int DEFAULT_WIDTH = 400;
    private const int DEFAULT_HEIGHT = 225;

    public function __construct(
        private FileRepository $fileRepository,
        private LoggerInterface $logger = new NullLogger(),
    ) {}

    /**
     * Get the first image file from a record's FAL field.
     *
     * @param string $table The database table name
     * @param int $uid The record UID
     * @param string $fieldName The FAL field name
     * @return FileInterface|null The file object or null if not found
     */
    public function getFirstImage(string $table, int $uid, string $fieldName): ?FileInterface
    {
        try {
            $fileReferences = $this->fileRepository->findByRelation(
                $table,
                $fieldName,
                $uid,
            );

            foreach ($fileReferences as $reference) {
                if (!$reference instanceof FileReference || $this->isHiddenReference($reference)) {
                    continue;
                }
                $file = $reference->getOriginalFile();
                if ($this->isImageFile($file)) {
                    return $file;
                }
            }

            return null;
        } catch (\Exception $exception) {
            $this->logger->warning('Failed to resolve image relation for record thumbnail', [
                'table' => $table,
                'uid' => $uid,
                'field' => $fieldName,
                'exception' => $exception,
            ]);
            return null;
        }
    }

    /**
     * Check if a file is an image.
     *
     * @param FileInterface $file The file to check
     * @return bool True if the file is an image
     */
    public function isImageFile(FileInterface $file): bool
    {
        $mimeType = $file->getMimeType();
        return str_starts_with($mimeType, 'image/');
    }

    /**
     * Get the thumbnail URL for a file.
     *
     * @param FileInterface $file The file to get a thumbnail for
     * @param int $width Thumbnail width
     * @param int $height Thumbnail height
     * @return string|null The thumbnail URL or null if processing failed
     */
    public function getThumbnailUrl(
        FileInterface $file,
        int $width = self::DEFAULT_WIDTH,
        int $height = self::DEFAULT_HEIGHT,
    ): ?string {
        try {
            $processingInstructions = [
                'width' => $width . 'c',
                'height' => $height . 'c',
            ];

            if (!$file instanceof File) {
                return null;
            }
            $processedFile = $file->process(
                ProcessedFile::CONTEXT_IMAGECROPSCALEMASK,
                $processingInstructions,
            );

            return $processedFile->getPublicUrl();
        } catch (\Exception $exception) {
            $this->logger->warning('Failed to process record thumbnail image', [
                'fileUid' => $file->getUid(),
                'exception' => $exception,
            ]);
            return null;
        }
    }

    /**
     * Get thumbnail data for a record.
     *
     * Returns an array with file and URL information suitable for Fluid templates.
     *
     * @param string $table The database table name
     * @param int $uid The record UID
     * @param string $fieldName The FAL field name
     * @return array{file: ?FileInterface, url: ?string, exists: bool}
     */
    public function getThumbnailData(string $table, int $uid, string $fieldName): array
    {
        $file = $this->getFirstImage($table, $uid, $fieldName);

        if (!$file instanceof FileInterface) {
            return [
                'file' => null,
                'url' => null,
                'exists' => false,
            ];
        }

        return [
            'file' => $file,
            'url' => $this->getThumbnailUrl($file),
            'exists' => true,
        ];
    }

    private function isHiddenReference(FileReference $reference): bool
    {
        try {
            return (bool)$reference->getProperty('hidden');
        } catch (\InvalidArgumentException) {
            return false;
        }
    }
}
