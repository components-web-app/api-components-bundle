<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\DependencyInjection;

use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\IriConverterInterface;
use ApiPlatform\Metadata\Post;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\ApiResource\UploadableHealthReport;
use Silverback\ApiComponentsBundle\ApiResource\UploadableOrphanDeletion;
use Silverback\ApiComponentsBundle\Command\CheckUploadableHealthCommand;
use Silverback\ApiComponentsBundle\DataProcessor\StateProcessor\UploadableHealthScanStateProcessor;
use Silverback\ApiComponentsBundle\DataProcessor\StateProcessor\UploadableOrphanDeletionStateProcessor;
use Silverback\ApiComponentsBundle\DataProvider\StateProvider\UploadableHealthReportStateProvider;
use Silverback\ApiComponentsBundle\Flysystem\FilesystemProvider;
use Silverback\ApiComponentsBundle\Helper\HealthCheck\Uploadable\UploadableConstraintScanner;
use Silverback\ApiComponentsBundle\Helper\HealthCheck\Uploadable\UploadableFileLister;
use Silverback\ApiComponentsBundle\Helper\HealthCheck\Uploadable\UploadableFileNameMatcher;
use Silverback\ApiComponentsBundle\Helper\HealthCheck\Uploadable\UploadableHealthChecker;
use Silverback\ApiComponentsBundle\Helper\HealthCheck\Uploadable\UploadableOrphanDeleter;
use Silverback\ApiComponentsBundle\Helper\Uploadable\UploadableFileManager;
use Silverback\ApiComponentsBundle\Message\CheckUploadableHealthMessage;
use Silverback\ApiComponentsBundle\MessageHandler\CheckUploadableHealthHandler;
use Silverback\ApiComponentsBundle\Repository\Core\FileInfoRepository;
use Silverback\ApiComponentsBundle\Repository\Report\UploadableHealthReportRepository;
use Silverback\ApiComponentsBundle\Tests\Helper\HealthCheck\Uploadable\InMemoryUploadableHealthReportRepository;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\Compiler\ResolveClassPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

class UploadableHealthServicesTest extends TestCase
{
    private const string BUS_ID = 'messenger.default_bus';
    private const string DETECTOR_ID = 'silverback.api_components.health_check.uploadable.checker';
    private const string DELETER_ID = 'silverback.api_components.health_check.uploadable.deleter';
    private const string LISTER_ID = 'silverback.api_components.health_check.uploadable.lister';
    private const string NAME_MATCHER_ID = 'silverback.api_components.health_check.uploadable.name_matcher';
    private const string CONSTRAINT_CHECKER_ID = 'silverback.api_components.health_check.uploadable.constraint_scanner';
    private const string HANDLER_ID = 'silverback.api_components.message_handler.check_uploadable_health';
    private const string STORE_ID = 'silverback.api_components.repository.uploadable_health_report';
    private const string COMMAND_ID = 'silverback.api_components.command.check_uploadable_health';

    public function test_the_report_is_stored_through_doctrine(): void
    {
        $container = $this->loadContainer(false);
        $definition = $container->getDefinition(self::STORE_ID);

        self::assertSame(UploadableHealthReportRepository::class, $definition->getClass());
        self::assertFalse($definition->isAutoconfigured());
        self::assertSame([ManagerRegistry::class], array_map('strval', $definition->getArguments()));
        self::assertSame(self::STORE_ID, (string) $container->getAlias(UploadableHealthReportRepository::class));
        self::assertSame(self::STORE_ID, (string) $container->getAlias('silverback.api_components.health_check.uploadable.report_store'));
        self::assertTrue($definition->hasTag('doctrine.repository_service'));
    }

    public function test_the_detector_is_wired_to_the_uploadable_fields_the_filesystems_and_every_imagine_cache_resolver(): void
    {
        $container = $this->loadContainer(false);
        $definition = $container->getDefinition(self::DETECTOR_ID);

        self::assertSame(UploadableHealthChecker::class, $definition->getClass());
        self::assertFalse($definition->isAutoconfigured());
        self::assertSame(ManagerRegistry::class, (string) $definition->getArgument('$registry'));
        self::assertSame('silverback.api_components.attribute_reader.uploadable', (string) $definition->getArgument('$uploadableAttributeReader'));
        self::assertSame('silverback.api_components.attribute_reader.publishable', (string) $definition->getArgument('$publishableAttributeReader'));
        self::assertSame(FilesystemProvider::class, (string) $definition->getArgument('$filesystemProvider'));
        self::assertSame(IriConverterInterface::class, (string) $definition->getArgument('$iriConverter'));
        self::assertSame(self::LISTER_ID, (string) $definition->getArgument('$lister'));
        self::assertSame(self::NAME_MATCHER_ID, (string) $definition->getArgument('$nameMatcher'));
        self::assertSame(FileInfoRepository::class, (string) $definition->getArgument('$fileInfoRepository'));
        self::assertSame(UploadableFileNameMatcher::class, $container->getDefinition(self::NAME_MATCHER_ID)->getClass());
        self::assertFalse($container->getDefinition(self::NAME_MATCHER_ID)->isAutoconfigured());
        self::assertSame(self::NAME_MATCHER_ID, (string) $container->getAlias(UploadableFileNameMatcher::class));
        $resolvers = $definition->getArgument('$cacheResolvers');
        self::assertInstanceOf(TaggedIteratorArgument::class, $resolvers);
        self::assertSame('liip_imagine.cache.resolver', $resolvers->getTag());
        self::assertSame([], $definition->getArgument('$excludedPaths'));
        self::assertSame(3600, $definition->getArgument('$minimumAge'));
        self::assertSame(self::CONSTRAINT_CHECKER_ID, (string) $definition->getArgument('$constraintChecker'));
        $logger = $definition->getArgument('$logger');
        self::assertInstanceOf(Reference::class, $logger);
        self::assertSame('logger', (string) $logger);
        self::assertSame(ContainerInterface::NULL_ON_INVALID_REFERENCE, $logger->getInvalidBehavior());
        self::assertSame(self::DETECTOR_ID, (string) $container->getAlias(UploadableHealthChecker::class));
        self::assertSame(UploadableFileLister::class, $container->getDefinition(self::LISTER_ID)->getClass());
        self::assertFalse($container->getDefinition(self::LISTER_ID)->isAutoconfigured());
        self::assertSame(self::LISTER_ID, (string) $container->getAlias(UploadableFileLister::class));
    }

    public function test_the_constraint_checker_reads_the_application_validator_metadata_its_composite_validators_and_the_upload_limits(): void
    {
        $container = $this->loadContainer(false);
        $definition = $container->getDefinition(self::CONSTRAINT_CHECKER_ID);

        self::assertSame(UploadableConstraintScanner::class, $definition->getClass());
        self::assertFalse($definition->isAutoconfigured());
        self::assertSame(['$metadataFactory' => 'validator', '$limits' => 'silverback.api_components.helper.upload_limits', '$compositeValidatorFactory' => 'validator.validator_factory'], array_map('strval', $definition->getArguments()));
        self::assertSame(ContainerInterface::EXCEPTION_ON_INVALID_REFERENCE, $definition->getArgument('$metadataFactory')->getInvalidBehavior());
        self::assertSame(ContainerInterface::NULL_ON_INVALID_REFERENCE, $definition->getArgument('$compositeValidatorFactory')->getInvalidBehavior());
        self::assertSame(self::CONSTRAINT_CHECKER_ID, (string) $container->getAlias(UploadableConstraintScanner::class));
    }

    public function test_the_deleter_deletes_through_the_uploadable_file_manager_and_logs_optionally(): void
    {
        $container = $this->loadContainer(false);
        $definition = $container->getDefinition(self::DELETER_ID);

        self::assertSame(UploadableOrphanDeleter::class, $definition->getClass());
        self::assertFalse($definition->isAutoconfigured());
        self::assertSame(
            [self::DETECTOR_ID, UploadableFileManager::class, FilesystemProvider::class, self::STORE_ID, 'logger'],
            array_map('strval', $definition->getArguments())
        );
        $logger = $definition->getArgument(4);
        self::assertInstanceOf(Reference::class, $logger);
        self::assertSame(ContainerInterface::NULL_ON_INVALID_REFERENCE, $logger->getInvalidBehavior());
        self::assertSame(self::DELETER_ID, (string) $container->getAlias(UploadableOrphanDeleter::class));
    }

    public function test_the_handler_handles_the_scan_message_without_relying_on_autoconfiguration(): void
    {
        $container = $this->loadContainer(false);
        $definition = $container->getDefinition(self::HANDLER_ID);

        self::assertSame(CheckUploadableHealthHandler::class, $definition->getClass());
        self::assertFalse($definition->isAutoconfigured());
        self::assertSame([['handles' => CheckUploadableHealthMessage::class]], $definition->getTag('messenger.message_handler'));
        self::assertSame([self::DETECTOR_ID, self::STORE_ID], array_map('strval', $definition->getArguments()));
        self::assertSame(self::HANDLER_ID, (string) $container->getAlias(CheckUploadableHealthHandler::class));
    }

    public function test_the_processors_and_provider_keep_their_class_names_as_service_ids(): void
    {
        $container = $this->loadContainer(false);

        foreach ([UploadableHealthScanStateProcessor::class, UploadableOrphanDeletionStateProcessor::class] as $id) {
            self::assertTrue($container->getDefinition($id)->hasTag('api_platform.state_processor'));
            self::assertFalse($container->getDefinition($id)->isAutoconfigured());
        }
        self::assertTrue($container->getDefinition(UploadableHealthReportStateProvider::class)->hasTag('api_platform.state_provider'));
        self::assertFalse($container->getDefinition(UploadableHealthReportStateProvider::class)->isAutoconfigured());
        self::assertSame(UploadableHealthScanStateProcessor::class, (string) $container->getAlias('silverback.api_components.api_platform.state_processor.uploadable_health_scan'));
        self::assertSame(UploadableOrphanDeletionStateProcessor::class, (string) $container->getAlias('silverback.api_components.api_platform.state_processor.uploadable_orphan_deletion'));
        self::assertSame(UploadableHealthReportStateProvider::class, (string) $container->getAlias('silverback.api_components.api_platform.state_provider.uploadable_health_report'));
        self::assertSame([self::DELETER_ID], array_map('strval', $container->getDefinition(UploadableOrphanDeletionStateProcessor::class)->getArguments()));
    }

    public function test_the_scan_processor_dispatches_the_scan_message_on_the_default_bus(): void
    {
        $container = $this->loadContainer();
        $detector = $this->createMock(UploadableHealthChecker::class);
        $detector->expects(self::never())->method('detect');
        $container->set(self::DETECTOR_ID, $detector);
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::once())
            ->method('dispatch')
            ->with(self::isInstanceOf(CheckUploadableHealthMessage::class))
            ->willReturnCallback(static fn (object $message) => new Envelope($message));
        $container->set(self::BUS_ID, $bus);

        self::assertNull($container->get(UploadableHealthScanStateProcessor::class)->process(null, new Post()));
        self::assertNull($container->get(UploadableHealthReportRepository::class)->fetch());
    }

    public function test_the_scan_processor_runs_the_scan_itself_when_there_is_no_message_bus(): void
    {
        $container = $this->loadContainer();
        $container->set(self::DETECTOR_ID, $this->detectorReturning([['adapter' => 'local', 'path' => 'a.png']]));

        self::assertNull($container->get(UploadableHealthScanStateProcessor::class)->process(null, new Post()));

        self::assertSame([['adapter' => 'local', 'path' => 'a.png']], $container->get(UploadableHealthReportRepository::class)->fetch()?->orphanedFiles);
    }

    public function test_the_handler_stores_the_detected_report(): void
    {
        $container = $this->loadContainer();
        $report = new UploadableHealthReport(new \DateTimeImmutable(), [['adapter' => 'local', 'path' => 'b.png']]);
        $detector = $this->createStub(UploadableHealthChecker::class);
        $detector->method('detect')->willReturn($report);
        $container->set(self::DETECTOR_ID, $detector);

        $container->get(self::HANDLER_ID)(new CheckUploadableHealthMessage());

        self::assertSame($report, $container->get(UploadableHealthReportRepository::class)->fetch());
        self::assertSame($report, $container->get(CheckUploadableHealthHandler::class)->scan());
    }

    public function test_the_provider_returns_the_stored_report_and_null_when_there_is_none(): void
    {
        $container = $this->loadContainer();
        $provider = $container->get(UploadableHealthReportStateProvider::class);

        self::assertNull($provider->provide(new Get()));

        $report = new UploadableHealthReport(new \DateTimeImmutable(), [], [['resource' => '/dummy_uploadables/1', 'adapter' => 'local', 'path' => 'm.png']]);
        $container->get(UploadableHealthReportRepository::class)->save($report);

        self::assertSame($report, $provider->provide(new Get()));
    }

    public function test_the_deletion_processor_deletes_the_selected_paths(): void
    {
        $container = $this->loadContainer();
        $result = new UploadableOrphanDeletion([['adapter' => 'local', 'path' => 'a.png']]);
        $deleter = $this->createMock(UploadableOrphanDeleter::class);
        $deleter->expects(self::once())->method('delete')->with(['a.png'])->willReturn($result);
        $container->set(self::DELETER_ID, $deleter);
        $request = new UploadableOrphanDeletion();
        $request->paths = ['a.png'];

        self::assertSame($result, $container->get(UploadableOrphanDeletionStateProcessor::class)->process($request, new Post()));
    }

    public function test_the_deletion_processor_deletes_every_orphaned_file_when_all_is_requested(): void
    {
        $container = $this->loadContainer();
        $deleter = $this->createMock(UploadableOrphanDeleter::class);
        $deleter->expects(self::once())->method('delete')->with(null)->willReturn(new UploadableOrphanDeletion());
        $container->set(self::DELETER_ID, $deleter);
        $request = new UploadableOrphanDeletion();
        $request->all = true;
        $request->paths = ['ignored.png'];

        $container->get(UploadableOrphanDeletionStateProcessor::class)->process($request, new Post());
    }

    public function test_the_deletion_processor_refuses_anything_but_a_deletion_request(): void
    {
        $container = $this->loadContainer();
        $container->set(self::DELETER_ID, $this->createStub(UploadableOrphanDeleter::class));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(UploadableOrphanDeletion::class);
        $container->get(UploadableOrphanDeletionStateProcessor::class)->process(null, new Post());
    }

    public function test_the_scan_command_is_registered_under_its_name(): void
    {
        $container = $this->loadContainer(false);
        $definition = $container->getDefinition(self::COMMAND_ID);

        self::assertSame(CheckUploadableHealthCommand::class, $definition->getClass());
        self::assertFalse($definition->isAutoconfigured());
        self::assertSame([['command' => 'silverback:api-components:check-uploadable-health'], ['command' => 'silverback:api-components:scan-orphaned-files']], $definition->getTag('console.command'));
        self::assertSame([self::HANDLER_ID], array_map('strval', $definition->getArguments()));
        self::assertSame(self::COMMAND_ID, (string) $container->getAlias(CheckUploadableHealthCommand::class));
    }

    public function test_the_scan_command_stores_the_report_and_prints_the_counts(): void
    {
        $container = $this->loadContainer();
        $container->set(self::DETECTOR_ID, $this->detectorReturning(
            [['adapter' => 'local', 'path' => 'a.png'], ['adapter' => 's3', 'path' => 'b.png']],
            [['resource' => '/dummy_uploadables/1', 'adapter' => 'local', 'path' => 'm.png']],
            [['adapter' => 'local', 'path' => 'logo.png']],
        ));
        $tester = new CommandTester($container->get(CheckUploadableHealthCommand::class));

        self::assertSame(0, $tester->execute([]));

        self::assertSame("Orphaned files: 2\nUnknown files: 1\nMissing files: 1\nInvalid files: 0\n", $tester->getDisplay());
        self::assertCount(2, $container->get(UploadableHealthReportRepository::class)->fetch()?->orphanedFiles ?? []);
    }

    public function test_the_scan_command_lists_the_paths_when_verbose(): void
    {
        $container = $this->loadContainer();
        $container->set(self::DETECTOR_ID, $this->detectorReturning(
            [['adapter' => 'local', 'path' => 'a.png']],
            [['resource' => '/dummy_uploadables/1', 'adapter' => 'local', 'path' => 'm.png']],
            [['adapter' => 'local', 'path' => 'logo.png']],
            [['resource' => '/dummy_uploadables/2', 'field' => 'file', 'adapter' => 'local', 'path' => 'big.png', 'violations' => ['Too many pixels.', 'Wrong type.']]],
        ));
        $tester = new CommandTester($container->get(CheckUploadableHealthCommand::class));

        $tester->execute([], ['verbosity' => OutputInterface::VERBOSITY_VERBOSE]);

        self::assertSame("Orphaned files: 1\n  local: a.png\nUnknown files: 1\n  local: logo.png\nMissing files: 1\n  local: m.png (/dummy_uploadables/1)\nInvalid files: 1\n  local: big.png (/dummy_uploadables/2 file)\n    Too many pixels.\n    Wrong type.\n", $tester->getDisplay());
    }

    public function test_the_scan_command_describes_itself(): void
    {
        $container = $this->loadContainer();
        $container->set(self::DETECTOR_ID, $this->detectorReturning([]));
        $command = $container->get(CheckUploadableHealthCommand::class);

        self::assertSame('silverback:api-components:check-uploadable-health', $command->getName());
        self::assertStringContainsString('never modifies or deletes', $command->getDescription());
    }

    /**
     * @param list<array{adapter: string, path: string}>                                                            $orphanedFiles
     * @param list<array{resource: string, adapter: string, path: string}>                                          $missingFiles
     * @param list<array{adapter: string, path: string}>                                                            $unknownFiles
     * @param list<array{resource: string, field: string, adapter: string, path: string, violations: list<string>}> $invalidFiles
     */
    private function detectorReturning(array $orphanedFiles, array $missingFiles = [], array $unknownFiles = [], array $invalidFiles = []): UploadableHealthChecker
    {
        $detector = $this->createStub(UploadableHealthChecker::class);
        $detector->method('detect')->willReturn(new UploadableHealthReport(new \DateTimeImmutable(), $orphanedFiles, $missingFiles, $unknownFiles, $invalidFiles));

        return $detector;
    }

    private function loadContainer(bool $withTestDoubles = true): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $loader = new PhpFileLoader($container, new FileLocator(__DIR__ . '/../../src/Resources/config'));
        $loader->load('services_health_check.php');
        (new ResolveClassPass())->process($container);
        if ($withTestDoubles) {
            $container->set(self::STORE_ID, new InMemoryUploadableHealthReportRepository());
        }

        return $container;
    }
}
