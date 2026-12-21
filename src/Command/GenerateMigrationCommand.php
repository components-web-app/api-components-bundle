<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Command;

use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\Generator\Exception\NoChangesDetected;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

final class GenerateMigrationCommand extends Command
{
    public const string NAME = 'cwa:api:generate-migration';
    private const string TEMPLATE = __DIR__ . '/../Resources/skeleton/migration/Migration.php.txt';

    public function __construct(private readonly ?DependencyFactory $migrations = null)
    {
        parent::__construct(self::NAME);
        $this->setDescription('Writes a migration for the changes to your entities, as doctrine:migrations:diff does, with no down() and without asking anything.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $configuration = $this->migrations?->getConfiguration();
        $namespace = array_key_first($configuration?->getMigrationDirectories() ?? []);
        if (null === $this->migrations || null === $configuration || null === $namespace) {
            $io->error('DoctrineMigrationsBundle must be enabled and configured with at least one migrations path.');

            return self::FAILURE;
        }

        $status = $this->migrations->getMigrationStatusCalculator();
        $notRun = \count($status->getNewMigrations());
        if ($notRun > 0) {
            $io->error(\sprintf('%d %s not been run. Run doctrine:migrations:migrate first, or the new migration would repeat the same changes.', $notRun, 1 === $notRun ? 'migration has' : 'migrations have'));

            return self::FAILURE;
        }
        $unknown = \count($status->getExecutedUnavailableMigrations());
        if ($unknown > 0) {
            $io->error(\sprintf('The database has run %d %s not in the project, so the new migration could undo those changes.', $unknown, 1 === $unknown ? 'migration that is' : 'migrations that are'));

            return self::FAILURE;
        }

        if (null === $configuration->getCustomTemplate()) {
            $configuration->setCustomTemplate(self::TEMPLATE);
        }

        try {
            $path = $this->migrations->getDiffGenerator()->generate(
                $this->migrations->getClassNameGenerator()->generateClassName($namespace),
                null,
                formatted: $configuration->isFormatted(),
                checkDbPlatform: false,
            );
        } catch (NoChangesDetected) {
            $io->success('No changes, so no migration was written.');

            return self::SUCCESS;
        }

        $io->text([\sprintf('Wrote %s', $path), 'Review it, then run doctrine:migrations:migrate.']);

        return self::SUCCESS;
    }
}
