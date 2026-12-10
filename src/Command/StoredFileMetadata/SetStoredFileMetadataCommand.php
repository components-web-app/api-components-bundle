<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Command\StoredFileMetadata;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: self::NAME)]
final class SetStoredFileMetadataCommand extends Command
{
    public const string NAME = 'silverback:api-components:stored-files:set-metadata';
    public const int DEFAULT_BATCH_SIZE = 50;

    public function __construct(private readonly StoredFileMetadataRewriter $rewriter)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Writes every stored upload and imagine variant again with the content disposition and Cache-Control a new upload gets. A one-off for files stored before 2.0.0-alpha.55.')
            ->setHelp('Each file is read and written back to the same path, because a copy keeps the old metadata on some adapters and Flysystem cannot change metadata in place. Only Google Cloud Storage and S3 adapters store the metadata; other adapters are rewritten unchanged. Variants that are not stored are left alone. Exits 1 if any file failed and 2 for an invalid option. Add -v to list each file.')
            ->addOption('class', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Only walk this uploadable class or its subclasses (repeatable)')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Count the files that would be written without writing them')
            ->addOption('batch-size', null, InputOption::VALUE_REQUIRED, 'Rows loaded per query', (string) self::DEFAULT_BATCH_SIZE);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $classes = $input->getOption('class');
        $uploadableClasses = $this->rewriter->uploadableClasses();
        foreach ($classes as $class) {
            if (!array_filter($uploadableClasses, static fn (string $uploadableClass): bool => is_a($uploadableClass, $class, true))) {
                $output->writeln(\sprintf('<error>"%s" is not an uploadable class.</error>', $class));

                return Command::INVALID;
            }
        }

        $batchSize = filter_var($input->getOption('batch-size'), \FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (false === $batchSize) {
            $output->writeln('<error>--batch-size must be a positive whole number.</error>');

            return Command::INVALID;
        }

        $dryRun = $input->getOption('dry-run');
        $counts = array_fill_keys(array_map(static fn (StoredFileMetadataStatus $status): string => $status->name, StoredFileMetadataStatus::cases()), 0);
        foreach ($this->rewriter->rewrite($classes, $dryRun, $batchSize) as $result) {
            ++$counts[$result->status->name];
            if ($output->isVerbose()) {
                $output->writeln(\sprintf('  %s: %s%s', strtolower($result->status->name), $result->path, null === $result->filter ? '' : \sprintf(' (%s)', $result->filter)));
            }
        }

        if ($dryRun) {
            $output->writeln(\sprintf('To write: %d', $counts[StoredFileMetadataStatus::Pending->name]));
        } else {
            $output->writeln(\sprintf('Written: %d', $counts[StoredFileMetadataStatus::Updated->name]));
        }
        $output->writeln(\sprintf('Missing: %d', $counts[StoredFileMetadataStatus::Missing->name]));
        $output->writeln(\sprintf('Failed: %d', $counts[StoredFileMetadataStatus::Failed->name]));

        return $counts[StoredFileMetadataStatus::Failed->name] ? Command::FAILURE : Command::SUCCESS;
    }
}
