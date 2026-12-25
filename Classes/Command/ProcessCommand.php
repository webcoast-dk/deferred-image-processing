<?php

declare(strict_types=1);

namespace WEBcoast\DeferredImageProcessing\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\FileProcessingAspect;
use TYPO3\CMS\Core\Resource\Exception\FileDoesNotExistException;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Resource\ResourceFactory;
use TYPO3\CMS\Core\Utility\GeneralUtility;

#[AsCommand('deferred_image_processing:process', description: 'Process all entries in deferred image processing file list')]
class ProcessCommand extends Command
{
    protected function configure()
    {
        $this->setDescription('Process all entries in deferred image processing file list')
            ->addArgument(
                'limit',
                InputArgument::OPTIONAL,
                'Limit the number of files to process, 0 for unlimited [default=10]'
            )
            ->addOption(
                'status',
                null,
                InputOption::VALUE_NONE,
                'Show status'
            );
    }

    /**
     * Executes the command for showing sys_log entries
     *
     * @param InputInterface  $input
     * @param OutputInterface $output
     *
     * @return int error code
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $status = $input->getOption('status');
        $io = new SymfonyStyle($input, $output);

        // An omitted or empty argument falls back to the default, `0` means unlimited
        $limit = (string)$input->getArgument('limit');
        if ($limit === '') {
            $limit = '10';
        }
        if (!ctype_digit($limit)) {
            $io->error(sprintf('The limit must be a non-negative integer (0 for unlimited), "%s" given.', $limit));
            return Command::INVALID;
        }
        $limit = (int)$limit;

        if ($status) {
            $io->title($this->getDescription());
            if ($output->isVerbose()) {
                $io->info($limit > 0 ? sprintf('Processing up to %d records...', $limit) : 'Processing all records...');
            }
        }

        $connectionPool = GeneralUtility::makeInstance(ConnectionPool::class);
        $resourceFactory = GeneralUtility::makeInstance(ResourceFactory::class);
        GeneralUtility::makeInstance(Context::class)->setAspect('fileProcessing', new FileProcessingAspect(false));

        $queryBuilder = $connectionPool->getQueryBuilderForTable('sys_file_processedfile');
        $queryBuilder
            ->select('uid', 'identifier', 'original', 'task_type', 'configuration')
            ->from('sys_file_processedfile')
            ->where($queryBuilder->expr()->eq('processed', $queryBuilder->createNamedParameter(0, Connection::PARAM_INT)));
        if ($limit > 0) {
            $queryBuilder->setMaxResults($limit);
        }
        $databaseRows = $queryBuilder->executeQuery()->fetchAllAssociative();

        if (empty($databaseRows)) {
            if ($status) {
                $io->info('No files pending processing.');
            }
            return Command::SUCCESS;
        }

        if ($status) {
            $io->createProgressBar();
            $io->progressStart(count($databaseRows));
        }

        foreach($databaseRows as $databaseRow) {
            if ($status && $output->isVerbose()) {
                $io->info(sprintf('Processing file "%s"...', $databaseRow['identifier']));
            }
            try {
                $configuration = unserialize($databaseRow['configuration']);

                $processedFile = $resourceFactory
                    ->getFileObject((int)$databaseRow['original'])
                    ->process($databaseRow['task_type'], $configuration);

                if ($processedFile->exists()) {
                    $queryBuilder = $connectionPool->getQueryBuilderForTable('sys_file_processedfile');
                    $queryBuilder
                        ->update('sys_file_processedfile')
                        ->where($queryBuilder->expr()->eq('uid', $queryBuilder->createNamedParameter($databaseRow['uid'])))
                        ->set('processed', true)
                        ->executeStatement();
                    if ($status && $output->isVerbose()) {
                        $io->success(sprintf('File "%s" processed successfully.', $databaseRow['identifier']));
                    }
                }
            } catch (FileDoesNotExistException $e) {
                if ($status) {
                    $io->warning(sprintf('Skipping error "%s"', $e->getMessage()));
                }
            }

            if ($status) {
                $io->progressAdvance();
            }
        }

        if ($status) {
            $io->progressFinish();
            $io->writeln('Done.');
        }

        return Command::SUCCESS;
    }
}
