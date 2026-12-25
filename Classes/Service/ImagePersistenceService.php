<?php

declare(strict_types=1);

namespace Webconsulting\ImageWorkbench\Service;

use TYPO3\CMS\Core\Resource\Enum\DuplicationBehavior;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\ProcessedFileRepository;
use TYPO3\CMS\Core\Utility\GeneralUtility;

final readonly class ImagePersistenceService
{
    public function __construct(
        private ProcessedFileRepository $processedFileRepository,
        private ImageFormatConverter $formatConverter,
    ) {}

    /**
     * Writes the image as a new file next to the source. An existing name is
     * never replaced: FAL appends a counter instead.
     */
    public function saveCopy(File $source, string $binary, string $desiredName, ?string $extension = null): File
    {
        $folder = $source->getParentFolder();
        if (!$folder->checkActionPermission('write')) {
            throw new \RuntimeException('No write permission for the target folder.', 1752910101);
        }

        $extension = strtolower($extension ?? $source->getExtension());
        $binary = $this->formatConverter->toExtension($binary, $extension);
        $base = pathinfo(trim($desiredName), PATHINFO_FILENAME) ?: $source->getNameWithoutExtension();
        $targetName = $source->getStorage()->sanitizeFileName($base . '.' . $extension, $folder);
        $temporaryPath = GeneralUtility::tempnam('image_workbench_', '.' . $extension);

        try {
            $written = @file_put_contents($temporaryPath, $binary);
            if ($written !== strlen($binary)) {
                throw new \RuntimeException('Failed to write temporary image file.', 1752910108);
            }
            GeneralUtility::fixPermissions($temporaryPath);

            return $source->getStorage()->addFile(
                $temporaryPath,
                $folder,
                $targetName,
                DuplicationBehavior::RENAME,
            );
        } finally {
            if (file_exists($temporaryPath)) {
                GeneralUtility::unlink_tempfile($temporaryPath);
            }
        }
    }

    /**
     * Replaces the file's contents and drops every processed variant, so no
     * thumbnail or cropped rendition keeps showing the old image.
     */
    public function overwrite(File $target, string $binary): File
    {
        if (!$target->checkActionPermission('write')) {
            throw new \RuntimeException('No write permission for the target file.', 1752910102);
        }

        $target->setContents($this->formatConverter->toExtension($binary, $target->getExtension()));
        foreach ($this->processedFileRepository->findAllByOriginalFile($target) as $processedFile) {
            $processedFile->delete(true);
        }

        return $target;
    }
}
