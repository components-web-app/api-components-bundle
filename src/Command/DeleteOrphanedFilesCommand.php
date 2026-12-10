<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Command;

use Silverback\ApiComponentsBundle\Helper\OrphanedFile\OrphanedFileDeleter;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: self::NAME)]
final class DeleteOrphanedFilesCommand extends Command
{
    public const string NAME = 'silverback:api-components:delete-orphaned-files';

    public function __construct(private readonly OrphanedFileDeleter $deleter)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Deletes orphaned stored files, with their imagine variants and file info, as a fresh scan finds them, and stores the report the admin API returns. Unknown and missing files are never deleted.')
            ->setHelp('Give the paths to delete, or --all to delete every orphaned file. Prints the number of deleted and rejected files; add -v to list them. Exits 1 when a file could not be deleted.')
            ->addArgument('paths', InputArgument::IS_ARRAY, 'The stored paths to delete, when they are orphaned')
            ->addOption('all', null, InputOption::VALUE_NONE, 'Delete every orphaned file; required when no path is given');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        /** @var list<string> $paths */
        $paths = $input->getArgument('paths');
        if (([] === $paths) === !$input->getOption('all')) {
            $output->writeln('<error>Give the paths to delete, or --all to delete every orphaned file.</error>');

            return Command::INVALID;
        }

        $deletion = $this->deleter->delete([] === $paths ? null : $paths);

        $output->writeln(\sprintf('Deleted files: %d', \count($deletion->deleted)));
        if ($output->isVerbose()) {
            foreach ($deletion->deleted as $file) {
                $output->writeln(\sprintf('  %s: %s', $file['adapter'], $file['path']));
            }
        }
        $output->writeln(\sprintf('Rejected files: %d', \count($deletion->rejected)));
        $failed = 0;
        foreach ($deletion->rejected as $file) {
            if (OrphanedFileDeleter::DELETE_FAILED === $file['reason']) {
                ++$failed;
            }
            if ($output->isVerbose()) {
                $output->writeln(\sprintf('  %s (%s)', $file['path'], $file['reason']));
            }
        }

        if (0 !== $failed) {
            $output->writeln(\sprintf('<error>%d file(s) could not be deleted.</error>', $failed));

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }
}
