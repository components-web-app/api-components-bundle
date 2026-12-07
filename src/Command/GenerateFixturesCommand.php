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

use Silverback\ApiComponentsBundle\Fixture\Asset\FixtureAssetManifest;
use Silverback\ApiComponentsBundle\Fixture\Asset\FixtureAssetStoreFactory;
use Silverback\ApiComponentsBundle\Fixture\Generator\ScaffoldGenerator;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'silverback:api-components:generate-fixtures',
    description: 'Walk the database and output an AbstractCwaScaffold-compatible PHP fixture class',
)]
final class GenerateFixturesCommand extends Command
{
    private const string IDENTIFIER = '[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*';

    public function __construct(
        private readonly ScaffoldGenerator $generator,
        private readonly FixtureAssetStoreFactory $assetStores,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('output', 'o', InputOption::VALUE_REQUIRED, 'Output file path; the class is named after the file', 'src/DataFixtures/GeneratedScaffold.php');
        $this->addOption('namespace', null, InputOption::VALUE_REQUIRED, 'Namespace of the generated class', 'App\\DataFixtures');
        $this->addOption('keep-timestamps', null, InputOption::VALUE_NONE, 'Write every publish date and go-live date exactly, instead of publishing past dates at load time');
        $this->addOption('assets-store', null, InputOption::VALUE_REQUIRED, 'Store stored files by content hash in this fixture asset store for this run: local or flysystem (fixtures.assets configures it)');
        $this->addOption('assets-dir', null, InputOption::VALUE_REQUIRED, 'Store stored files by content hash in this local folder for this run');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        /** @var string $outputPath */
        $outputPath = $input->getOption('output');
        $className = pathinfo($outputPath, \PATHINFO_FILENAME);
        if (1 !== preg_match('/^' . self::IDENTIFIER . '$/', $className)) {
            $output->writeln(\sprintf('<error>The output file name "%s" is not a valid PHP class name, so the class could not be named after it.</error>', $className));

            return Command::FAILURE;
        }
        $namespace = trim((string) $input->getOption('namespace'), '\\');
        if (1 !== preg_match('/^' . self::IDENTIFIER . '(\\\\' . self::IDENTIFIER . ')*$/', $namespace)) {
            $output->writeln(\sprintf('<error>"%s" is not a valid PHP namespace.</error>', $namespace));

            return Command::FAILURE;
        }

        $outputDirectory = \dirname($outputPath);
        if (!is_dir($outputDirectory)) {
            $output->writeln(\sprintf('<error>The fixture class could not be written to %s: the directory %s does not exist.</error>', $outputPath, $outputDirectory));

            return Command::FAILURE;
        }
        if (!is_writable($outputDirectory)) {
            $output->writeln(\sprintf('<error>The fixture class could not be written to %s: the directory %s is not writable.</error>', $outputPath, $outputDirectory));

            return Command::FAILURE;
        }
        try {
            /** @var string|null $store */
            $store = $input->getOption('assets-store');
            /** @var string|null $directory */
            $directory = $input->getOption('assets-dir');
            $assetStore = $this->assetStores->forGeneration($outputDirectory, $store, $directory);
        } catch (\InvalidArgumentException $exception) {
            $output->writeln(\sprintf('<error>%s</error>', $exception->getMessage()));

            return Command::INVALID;
        }

        $manifestPath = FixtureAssetManifest::pathFor($outputDirectory, $className);
        $previousHashes = [];
        $otherHashes = [];
        $invalidManifest = null;
        if (null !== $assetStore && $assetStore->isLocal()) {
            if (is_file($manifestPath)) {
                try {
                    $previousHashes = FixtureAssetManifest::fromFile($manifestPath)->hashes();
                } catch (\RuntimeException) {
                    $invalidManifest = 'The previous asset manifest is not valid';
                }
            }
            foreach (glob(FixtureAssetManifest::pathFor($outputDirectory, '*')) ?: [] as $otherManifestPath) {
                if ($otherManifestPath === $manifestPath) {
                    continue;
                }
                try {
                    $otherHashes = [...$otherHashes, ...FixtureAssetManifest::fromFile($otherManifestPath)->hashes()];
                } catch (\RuntimeException) {
                    $invalidManifest ??= \sprintf('The fixture asset manifest %s is not valid', $otherManifestPath);
                }
            }
        }

        $assetsDirectory = $outputDirectory . '/assets';
        $scaffold = $this->generator->generate($namespace, $className, $assetsDirectory, (bool) $input->getOption('keep-timestamps'), null, $assetStore);
        if (false === @file_put_contents($outputPath, $scaffold->code)) {
            $output->writeln(\sprintf('<error>The fixture class could not be written to %s: %s</error>', $outputPath, error_get_last()['message'] ?? 'unknown error'));

            return Command::FAILURE;
        }

        $output->writeln(\sprintf('<info>Fixture class written to %s</info>', $outputPath));
        if (null !== $assetStore && null !== $scaffold->assetManifest) {
            if (false === @file_put_contents($manifestPath, $scaffold->assetManifest->toJson())) {
                $output->writeln(\sprintf('<error>The fixture asset manifest could not be written to %s: %s</error>', $manifestPath, error_get_last()['message'] ?? 'unknown error'));

                return Command::FAILURE;
            }
            $output->writeln(\sprintf('<info>%d stored file(s) in the fixture asset store %s, listed in %s</info>', $scaffold->assetCount, $assetStore->description, $manifestPath));
            if (null !== $invalidManifest) {
                $output->writeln(\sprintf('<comment>%s, so no asset was deleted from the fixture asset store.</comment>', $invalidManifest));
            } elseif ($assetStore->isLocal()) {
                $pruned = $assetStore->pruneDropped($previousHashes, [...$scaffold->assetManifest->hashes(), ...$otherHashes]);
                if ([] !== $pruned) {
                    $output->writeln(\sprintf('<info>%d asset(s) no longer in the manifest deleted from the fixture asset store</info>', \count($pruned)));
                }
            } else {
                $output->writeln(\sprintf('<comment>Assets no longer in any manifest stay in the store until silverback:api-components:prune-fixture-assets %s is run.</comment>', $manifestPath));
            }
        } elseif ($scaffold->assetCount > 0) {
            $output->writeln(\sprintf('<info>%d stored file(s) exported to %s</info>', $scaffold->assetCount, $assetsDirectory));
        }
        if ([] !== $scaffold->notReproduced) {
            $output->writeln(\sprintf('<comment>%d item(s) could not be reproduced:</comment>', \count($scaffold->notReproduced)));
            foreach ($scaffold->notReproduced as $message) {
                $output->writeln('  - ' . $message);
            }
        }

        return Command::SUCCESS;
    }
}
