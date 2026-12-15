<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Maker;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\Migrations\Configuration\Configuration;
use Doctrine\Migrations\Configuration\Connection\ExistingConnection;
use Doctrine\Migrations\Configuration\Migration\ExistingConfiguration;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\MigratorConfiguration;
use Doctrine\Migrations\Version\Version;

final class DoctrineMigrationsFixture
{
    public readonly string $namespace;
    public readonly string $directory;
    public readonly DependencyFactory $dependencyFactory;
    private readonly Configuration $configuration;
    private readonly Connection $connection;

    /**
     * @param array<string, string> $extraDirectories
     */
    public function __construct(?Connection $connection = null, array $extraDirectories = [])
    {
        $id = bin2hex(random_bytes(8));
        $this->namespace = 'Silverback\\ApiComponentsBundle\\Tests\\Maker\\GeneratedMigrations\\M' . $id;
        $this->directory = sys_get_temp_dir() . '/cwa-rename-migrations-' . $id;
        mkdir($this->directory);

        $this->configuration = $configuration = new Configuration();
        $configuration->addMigrationsDirectory($this->namespace, $this->directory);
        foreach ($extraDirectories as $namespace => $directory) {
            $configuration->addMigrationsDirectory($namespace, $directory);
        }

        $this->connection = $connection ?? DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->dependencyFactory = $this->newDependencyFactory();
    }

    public function __destruct()
    {
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($this->directory)) {
            rmdir($this->directory);
        }
    }

    /**
     * @return list<string>
     */
    public function generatedFiles(): array
    {
        return glob($this->directory . '/*.php') ?: [];
    }

    public function hasGenerated(): bool
    {
        return [] !== $this->generatedFiles();
    }

    public function generatedPath(): string
    {
        $files = $this->generatedFiles();
        if (1 !== \count($files)) {
            throw new \LogicException(\sprintf('Expected exactly one generated migration, found %d.', \count($files)));
        }

        return $files[0];
    }

    public function generatedSource(): string
    {
        return (string) file_get_contents($this->generatedPath());
    }

    public function migrate(string $direction, bool $dryRun = false): void
    {
        $path = $this->generatedPath();
        $version = new Version($this->namespace . '\\' . basename($path, '.php'));
        $dependencyFactory = $this->newDependencyFactory();
        $dependencyFactory->getMetadataStorage()->ensureInitialized();
        $plan = $dependencyFactory->getMigrationPlanCalculator()->getPlanForVersions([$version], $direction);
        $dependencyFactory->getMigrator()->migrate($plan, (new MigratorConfiguration())->setDryRun($dryRun));
    }

    private function newDependencyFactory(): DependencyFactory
    {
        return DependencyFactory::fromConnection(new ExistingConfiguration($this->configuration), new ExistingConnection($this->connection));
    }
}
