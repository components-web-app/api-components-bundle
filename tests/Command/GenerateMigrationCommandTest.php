<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Command;

use Cwa\ApiBundle\Command\GenerateMigrationCommand;
use Cwa\ApiBundle\Tests\Maker\DoctrineMigrationsFixture;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Provider\SchemaProvider;
use Doctrine\Migrations\Version\Direction;
use Doctrine\Migrations\Version\ExecutionResult;
use Doctrine\Migrations\Version\Version;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class GenerateMigrationCommandTest extends TestCase
{
    private Connection $connection;
    private DoctrineMigrationsFixture $migrations;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->migrations = new DoctrineMigrationsFixture($this->connection);
    }

    public function test_it_writes_a_migration_with_no_down_and_asks_nothing(): void
    {
        $this->entitiesNeedATable();

        $tester = $this->runCommand();

        self::assertSame(0, $tester->getStatusCode());
        self::assertStringContainsString($this->migrations->generatedPath(), $this->display($tester));
        self::assertStringContainsString('Review it, then run doctrine:migrations:migrate', $this->display($tester));
        $source = $this->migrations->generatedSource();
        self::assertStringContainsString('CREATE TABLE hero_block', $source);
        self::assertStringNotContainsString('function down', $source);
        self::assertStringNotContainsString('<', substr($source, 5));

        $this->migrations->migrate('up');

        self::assertTrue($this->connection->createSchemaManager()->tablesExist(['hero_block']));
    }

    public function test_it_uses_the_projects_own_migration_template(): void
    {
        $this->entitiesNeedATable();
        $template = tempnam(sys_get_temp_dir(), 'cwa-template-');
        file_put_contents($template, "<?php\n\nfinal class <className> { public const string OURS = 'yes'; }\n");
        $this->migrations->dependencyFactory->getConfiguration()->setCustomTemplate($template);

        try {
            $this->runCommand();
        } finally {
            unlink($template);
        }

        self::assertStringContainsString('OURS', $this->migrations->generatedSource());
    }

    public function test_it_writes_nothing_and_succeeds_when_nothing_changed(): void
    {
        $this->schemaIs(new Schema());

        $tester = $this->runCommand();

        self::assertSame(0, $tester->getStatusCode());
        self::assertStringContainsString('No changes', $this->display($tester));
        self::assertFalse($this->migrations->hasGenerated());
    }

    public function test_it_refuses_while_a_migration_has_not_been_run(): void
    {
        $this->entitiesNeedATable();
        file_put_contents($this->migrations->directory . '/Version1.php', \sprintf(
            "<?php\n\nnamespace %s;\n\nfinal class Version1 extends \\Doctrine\\Migrations\\AbstractMigration { public function up(\\Doctrine\\DBAL\\Schema\\Schema \$schema): void {} }\n",
            $this->migrations->namespace,
        ));

        $tester = $this->runCommand();

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('1 migration has not been run', $this->display($tester));
        self::assertCount(1, $this->migrations->generatedFiles());
    }

    public function test_it_refuses_when_the_database_ran_a_migration_the_project_does_not_have(): void
    {
        $this->entitiesNeedATable();
        $storage = $this->migrations->dependencyFactory->getMetadataStorage();
        $storage->ensureInitialized();
        $storage->complete(new ExecutionResult(new Version('DoctrineMigrations\Version1'), Direction::UP));

        $tester = $this->runCommand();

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('1 migration that is not in the project', $this->display($tester));
        self::assertFalse($this->migrations->hasGenerated());
    }

    public function test_it_needs_doctrine_migrations_to_be_configured(): void
    {
        $tester = new CommandTester(new GenerateMigrationCommand());

        self::assertSame(1, $tester->execute([]));
        self::assertStringContainsString('DoctrineMigrationsBundle must be enabled', $this->display($tester));
    }

    private function entitiesNeedATable(): void
    {
        $schema = new Schema();
        $table = $schema->createTable('hero_block');
        $table->addColumn('id', 'integer');
        $this->schemaIs($schema);
    }

    private function schemaIs(Schema $schema): void
    {
        $provider = $this->createStub(SchemaProvider::class);
        $provider->method('createSchema')->willReturn($schema);
        $this->migrations->dependencyFactory->setService(SchemaProvider::class, $provider);
    }

    private function runCommand(): CommandTester
    {
        $tester = new CommandTester(new GenerateMigrationCommand($this->migrations->dependencyFactory));
        $tester->execute([], ['interactive' => true]);

        return $tester;
    }

    private function display(CommandTester $tester): string
    {
        return (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
    }
}
