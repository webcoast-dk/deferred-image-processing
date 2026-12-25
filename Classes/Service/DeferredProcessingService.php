<?php

declare(strict_types=1);

namespace WEBcoast\DeferredImageProcessing\Service;

use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\FileProcessingAspect;
use TYPO3\CMS\Core\Locking\ResourceMutex;
use TYPO3\CMS\Core\Resource\ProcessedFile;
use TYPO3\CMS\Core\Resource\ResourceFactory;
use TYPO3\CMS\Core\Resource\Service\ImageProcessingService;

/**
 * Processes a deferred image, while making sure that only one process at a time works on the same image
 */
class DeferredProcessingService
{
    public function __construct(
        private readonly ResourceFactory $resourceFactory,
        private readonly Context $context,
        private readonly ResourceMutex $locker,
    ) {}

    /**
     * @param array{uid: int|string, original: int|string, task_type: string, configuration: string} $databaseRow
     */
    public function process(array $databaseRow): ProcessedFile
    {
        // Disable deferring through the context, as the configuration is part of the processed file's lookup and
        // file name and must therefore stay exactly as it is stored
        $this->context->setAspect('fileProcessing', new FileProcessingAspect(false));

        // This is the lock of the core's `ImageProcessingService`. The service itself can not be used, as it checks
        // for an existing file before acquiring the lock. As deferred records already contain the checksum, it would
        // return a file, that is still being written by another process.
        $this->locker->acquireLock(ImageProcessingService::class, (string)$databaseRow['uid']);
        try {
            // Loads the record again and returns the existing file, if another process created it in the meantime
            return $this->resourceFactory
                ->getFileObject((int)$databaseRow['original'])
                ->process($databaseRow['task_type'], unserialize($databaseRow['configuration']));
        } finally {
            $this->locker->releaseLock(ImageProcessingService::class);
        }
    }
}
