<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Command\StoredFileMetadata;

use League\Flysystem\Filesystem;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use League\Flysystem\UnableToReadFile;
use PHPUnit\Framework\Attributes\DataProvider;
use Silverback\ApiComponentsBundle\AttributeReader\UploadableAttributeReader;
use Silverback\ApiComponentsBundle\Command\StoredFileMetadata\SetStoredFileMetadataCommand;
use Silverback\ApiComponentsBundle\Command\StoredFileMetadata\StoredFileMetadataRewriter;
use Silverback\ApiComponentsBundle\DependencyInjection\SilverbackApiComponentsExtension;
use Silverback\ApiComponentsBundle\Flysystem\FilesystemFactory;
use Silverback\ApiComponentsBundle\Flysystem\FilesystemProvider;
use Silverback\ApiComponentsBundle\Helper\Uploadable\UploadableCacheControl;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyMultipleUploadable;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyUploadable;
use Silverback\ApiComponentsBundle\Tests\Helper\OrphanedResource\OrphanedResourceDatabaseTestCase;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\ServiceLocator;

class SetStoredFileMetadataCommandTest extends OrphanedResourceDatabaseTestCase
{
    private Filesystem $filesystem;
    private InMemoryFilesystemAdapter $adapter;
    private SetStoredFileMetadataCommand $command;
    private CommandTester $tester;

    protected function setUp(): void
    {
        parent::setUp();
        $this->adapter = new class extends InMemoryFilesystemAdapter {
            public function readStream(string $path)
            {
                if (str_starts_with($path, 'broken')) {
                    throw UnableToReadFile::fromLocation($path);
                }

                return parent::readStream($path);
            }
        };
        $this->filesystem = new Filesystem($this->adapter);
        $rewriter = new StoredFileMetadataRewriter(
            $this->registry,
            new UploadableAttributeReader($this->registry, true),
            new FilesystemProvider(new ServiceLocator(['local' => fn () => $this->filesystem])),
            new UploadableCacheControl(new FilesystemFactory(new ServiceLocator([])), null, null),
        );
        $this->command = new SetStoredFileMetadataCommand($rewriter);
        $this->tester = new CommandTester($this->command);
    }

    public function test_the_command_and_its_rewriter_are_registered_on_their_own_and_take_imagine_only_when_it_exists(): void
    {
        $container = new ContainerBuilder();
        (new PhpFileLoader($container, new FileLocator(__DIR__ . '/../../../src/Resources/config')))->load('services_stored_file_metadata.php');

        $command = $container->getDefinition('silverback.api_components.command.set_stored_file_metadata');
        self::assertSame(SetStoredFileMetadataCommand::class, $command->getClass());
        self::assertSame([['command' => 'silverback:api-components:stored-files:set-metadata']], $command->getTag('console.command'));
        self::assertSame('silverback.api_components.command.set_stored_file_metadata', (string) $container->getAlias(SetStoredFileMetadataCommand::class));
        self::assertSame('silverback.api_components.stored_file_metadata.rewriter', (string) $container->getAlias(StoredFileMetadataRewriter::class));
        $imagine = $container->getDefinition('silverback.api_components.stored_file_metadata.rewriter')->getArgument(4);
        self::assertInstanceOf(Reference::class, $imagine);
        self::assertSame('liip_imagine.cache.manager', (string) $imagine);
        self::assertSame(ContainerInterface::NULL_ON_INVALID_REFERENCE, $imagine->getInvalidBehavior());
    }

    public function test_the_bundle_extension_loads_the_command(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.project_dir', sys_get_temp_dir());
        $container->setParameter('kernel.debug', false);
        $container->setParameter('api_components.imagine_enabled', false);

        (new SilverbackApiComponentsExtension())->load([[
            'refresh_token' => ['handler_id' => 'app.refresh_token.storage', 'cookie_name' => 'api_components', 'ttl' => 604800, 'database_user_provider' => 'database'],
            'website_name' => 'Test Website',
            'user' => ['class_name' => 'App\Entity\User'],
        ]], $container);

        self::assertSame(SetStoredFileMetadataCommand::class, $container->findDefinition(SetStoredFileMetadataCommand::class)->getClass());
    }

    public function test_it_writes_every_stored_file_and_counts_what_it_did(): void
    {
        $this->store(new DummyUploadable(), 'photo-1a2b3c4d.png');
        $this->store(new DummyUploadable(), 'missing-1a2b3c4d.png', false);

        self::assertSame(Command::SUCCESS, $this->tester->execute([]));

        self::assertSame("Written: 1\nMissing: 1\nFailed: 0\n", $this->tester->getDisplay());
    }

    public function test_verbose_lists_each_file_with_what_happened_to_it(): void
    {
        $this->store(new DummyUploadable(), 'photo-1a2b3c4d.png');

        $this->tester->execute([], ['verbosity' => OutputInterface::VERBOSITY_VERBOSE]);

        self::assertSame("  updated: photo-1a2b3c4d.png\nWritten: 1\nMissing: 0\nFailed: 0\n", $this->tester->getDisplay());
    }

    public function test_a_dry_run_counts_what_it_would_write(): void
    {
        $this->store(new DummyUploadable(), 'photo-1a2b3c4d.png');

        self::assertSame(Command::SUCCESS, $this->tester->execute(['--dry-run' => true]));

        self::assertSame("To write: 1\nMissing: 0\nFailed: 0\n", $this->tester->getDisplay());
    }

    public function test_a_file_that_fails_makes_the_run_exit_1_after_the_others(): void
    {
        $this->store(new DummyUploadable(), 'broken-1a2b3c4d.png');
        $this->store(new DummyUploadable(), 'photo-1a2b3c4d.png');

        self::assertSame(Command::FAILURE, $this->tester->execute([]));

        self::assertSame("Written: 1\nMissing: 0\nFailed: 1\n", $this->tester->getDisplay());
    }

    public function test_a_class_option_limits_the_walk_to_that_class(): void
    {
        $this->store(new DummyUploadable(), 'photo-1a2b3c4d.png');
        $this->store(new DummyMultipleUploadable(), 'other-1a2b3c4d.png');

        self::assertSame(Command::SUCCESS, $this->tester->execute(['--class' => [DummyMultipleUploadable::class]]));

        self::assertSame("Written: 1\nMissing: 0\nFailed: 0\n", $this->tester->getDisplay());
    }

    public function test_a_class_that_is_not_uploadable_is_refused_before_anything_is_written(): void
    {
        $this->store(new DummyUploadable(), 'photo-1a2b3c4d.png');

        self::assertSame(Command::INVALID, $this->tester->execute(['--class' => [DummyUploadable::class, \stdClass::class]]));

        self::assertSame("\"stdClass\" is not an uploadable class.\n", $this->tester->getDisplay());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidBatchSizes(): iterable
    {
        yield 'zero' => ['0'];
        yield 'negative' => ['-1'];
        yield 'not a number' => ['abc'];
        yield 'a fraction' => ['1.5'];
        yield 'a number in another base' => ['0x5'];
        yield 'a number with text after it' => ['5x'];
        yield 'a number with text before it' => ['x5'];
    }

    #[DataProvider('invalidBatchSizes')]
    public function test_a_batch_size_that_is_not_a_positive_whole_number_is_refused(string $batchSize): void
    {
        self::assertSame(Command::INVALID, $this->tester->execute(['--batch-size' => $batchSize]));

        self::assertSame("--batch-size must be a positive whole number.\n", $this->tester->getDisplay());
    }

    public function test_the_batch_size_defaults_to_50_and_any_positive_size_walks_every_row(): void
    {
        self::assertSame('50', $this->command->getDefinition()->getOption('batch-size')->getDefault());
        $this->store(new DummyUploadable(), 'a-1a2b3c4d.png');
        $this->store(new DummyUploadable(), 'b-1a2b3c4d.png');

        self::assertSame(Command::SUCCESS, $this->tester->execute(['--batch-size' => '1']));

        self::assertSame("Written: 2\nMissing: 0\nFailed: 0\n", $this->tester->getDisplay());
    }

    private function store(object $object, string $path, bool $write = true): void
    {
        $object->setFilename($path);
        $this->persist($object);
        $this->entityManager->flush();
        if ($write) {
            $this->filesystem->write($path, 'content');
        }
    }
}
