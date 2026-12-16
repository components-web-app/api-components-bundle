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
use Silverback\ApiComponentsBundle\ApiResource\ContentHealthReport;
use Silverback\ApiComponentsBundle\ApiResource\ContentOrphanDeletion;
use Silverback\ApiComponentsBundle\Command\CheckContentHealthCommand;
use Silverback\ApiComponentsBundle\DataProcessor\StateProcessor\ContentHealthScanStateProcessor;
use Silverback\ApiComponentsBundle\DataProcessor\StateProcessor\ContentOrphanDeletionStateProcessor;
use Silverback\ApiComponentsBundle\DataProvider\StateProvider\ContentHealthReportStateProvider;
use Silverback\ApiComponentsBundle\Factory\HealthCheck\ContentOrphansChangedEmailFactory;
use Silverback\ApiComponentsBundle\Helper\HealthCheck\Content\ContentOrphanDeleter;
use Silverback\ApiComponentsBundle\Helper\HealthCheck\Content\ContentOrphanNotificationResult;
use Silverback\ApiComponentsBundle\Helper\HealthCheck\Content\ContentOrphanNotifier;
use Silverback\ApiComponentsBundle\Helper\HealthCheck\Content\ContentOrphanReportChange;
use Silverback\ApiComponentsBundle\Helper\HealthCheck\Content\ContentOrphanScanner;
use Silverback\ApiComponentsBundle\Helper\RefererUrlResolver;
use Silverback\ApiComponentsBundle\Message\CheckContentHealthMessage;
use Silverback\ApiComponentsBundle\MessageHandler\CheckContentHealthHandler;
use Silverback\ApiComponentsBundle\Repository\Report\ContentHealthReportRepository;
use Silverback\ApiComponentsBundle\Tests\Helper\HealthCheck\Content\InMemoryContentHealthReportRepository;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\Compiler\ResolveClassPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

class ContentHealthServicesTest extends TestCase
{
    private const string BUS_ID = 'messenger.default_bus';
    private const string DETECTOR_ID = 'silverback.api_components.health_check.content.orphan_scanner';
    private const string HANDLER_ID = 'silverback.api_components.message_handler.check_content_health';
    private const string STORE_ID = 'silverback.api_components.repository.content_health_report';
    private const string NOTIFIER_ID = 'silverback.api_components.health_check.content.notifier';
    private const string EMAIL_FACTORY_ID = 'silverback.api_components.factory.health_check.content_orphans_changed_email';

    public function test_the_report_is_stored_through_doctrine(): void
    {
        $container = $this->loadContainer(false);
        $definition = $container->getDefinition(self::STORE_ID);

        self::assertSame(ContentHealthReportRepository::class, $definition->getClass());
        self::assertFalse($definition->isAutoconfigured());
        self::assertSame([ManagerRegistry::class], array_map('strval', $definition->getArguments()));
        self::assertSame(self::STORE_ID, (string) $container->getAlias(ContentHealthReportRepository::class));
        self::assertSame(self::STORE_ID, (string) $container->getAlias('silverback.api_components.health_check.content.report_store'));
        self::assertTrue($definition->hasTag('doctrine.repository_service'));
    }

    public function test_the_notifier_is_wired_to_the_mailer_the_email_factory_the_link_resolver_and_an_optional_logger(): void
    {
        $container = $this->loadContainer(false);
        $definition = $container->getDefinition(self::NOTIFIER_ID);

        self::assertSame(ContentOrphanNotifier::class, $definition->getClass());
        self::assertFalse($definition->isAutoconfigured());
        self::assertSame(MailerInterface::class, (string) $definition->getArgument('$mailer'));
        self::assertSame(self::EMAIL_FACTORY_ID, (string) $definition->getArgument('$emailFactory'));
        self::assertSame(RefererUrlResolver::class, (string) $definition->getArgument('$urlResolver'));
        self::assertSame([], $definition->getArgument('$recipients'));
        self::assertSame('/_cwa/orphaned', $definition->getArgument('$adminPagePath'));
        $logger = $definition->getArgument('$logger');
        self::assertInstanceOf(Reference::class, $logger);
        self::assertSame('logger', (string) $logger);
        self::assertSame(ContainerInterface::NULL_ON_INVALID_REFERENCE, $logger->getInvalidBehavior());
        self::assertSame(self::NOTIFIER_ID, (string) $container->getAlias(ContentOrphanNotifier::class));
    }

    public function test_the_email_factory_renders_with_twig(): void
    {
        $container = $this->loadContainer();
        $definition = $container->getDefinition(self::EMAIL_FACTORY_ID);

        self::assertSame(ContentOrphansChangedEmailFactory::class, $definition->getClass());
        self::assertFalse($definition->isAutoconfigured());
        self::assertSame('twig', (string) $definition->getArgument('$twig'));
        self::assertSame('Orphaned resources changed on {{ website_name }}', $definition->getArgument('$subject'));
        self::assertSame(self::EMAIL_FACTORY_ID, (string) $container->getAlias(ContentOrphansChangedEmailFactory::class));
    }

    public function test_the_detector_is_wired_to_doctrine_the_publishable_reader_the_iri_converter_and_the_component_relations(): void
    {
        $container = $this->loadContainer();
        $definition = $container->getDefinition(self::DETECTOR_ID);

        self::assertSame(ContentOrphanScanner::class, $definition->getClass());
        self::assertFalse($definition->isAutoconfigured());
        self::assertSame(
            [ManagerRegistry::class, 'silverback.api_components.attribute_reader.publishable', IriConverterInterface::class, 'silverback.api_components.helper.component_relations'],
            array_map('strval', $definition->getArguments())
        );
        self::assertSame(self::DETECTOR_ID, (string) $container->getAlias(ContentOrphanScanner::class));
    }

    public function test_the_handler_handles_the_scan_message_without_relying_on_autoconfiguration(): void
    {
        $definition = $this->loadContainer()->getDefinition(self::HANDLER_ID);

        self::assertFalse($definition->isAutoconfigured());
        self::assertSame([['handles' => CheckContentHealthMessage::class]], $definition->getTag('messenger.message_handler'));
    }

    public function test_the_processor_and_provider_keep_their_class_names_as_service_ids(): void
    {
        $container = $this->loadContainer();

        self::assertTrue($container->getDefinition(ContentHealthScanStateProcessor::class)->hasTag('api_platform.state_processor'));
        self::assertTrue($container->getDefinition(ContentHealthReportStateProvider::class)->hasTag('api_platform.state_provider'));
        self::assertSame(ContentHealthScanStateProcessor::class, (string) $container->getAlias('silverback.api_components.api_platform.state_processor.content_health_scan'));
        self::assertSame(ContentHealthReportStateProvider::class, (string) $container->getAlias('silverback.api_components.api_platform.state_provider.content_health_report'));
    }

    public function test_the_processor_dispatches_the_scan_message_on_the_default_bus(): void
    {
        $container = $this->loadContainer();
        $detector = $this->createMock(ContentOrphanScanner::class);
        $detector->expects(self::never())->method('detect');
        $container->set(self::DETECTOR_ID, $detector);
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::once())
            ->method('dispatch')
            ->with(self::isInstanceOf(CheckContentHealthMessage::class))
            ->willReturnCallback(static fn (object $message) => new Envelope($message));
        $container->set(self::BUS_ID, $bus);

        self::assertNull($container->get(ContentHealthScanStateProcessor::class)->process(null, new Post()));
    }

    public function test_the_processor_runs_the_scan_itself_when_there_is_no_message_bus(): void
    {
        $container = $this->loadContainer();
        $container->set(self::DETECTOR_ID, $this->detectorReturning(['/_/component_groups/1']));

        self::assertNull($container->get(ContentHealthScanStateProcessor::class)->process(null, new Post()));

        self::assertSame(['/_/component_groups/1'], $container->get(ContentHealthReportRepository::class)->fetch()?->componentGroups);
        self::assertNull($container->get(ContentHealthReportRepository::class)->fetchNotified());
    }

    public function test_the_handler_stores_the_detected_report(): void
    {
        $container = $this->loadContainer();
        $container->set(self::DETECTOR_ID, $this->detectorReturning(['/_/component_groups/2']));

        $container->get(self::HANDLER_ID)(new CheckContentHealthMessage());

        self::assertSame(['/_/component_groups/2'], $container->get(ContentHealthReportRepository::class)->fetch()?->componentGroups);
    }

    public function test_the_provider_returns_the_stored_report_and_null_when_there_is_none(): void
    {
        $container = $this->loadContainer();
        $provider = $container->get(ContentHealthReportStateProvider::class);

        self::assertNull($provider->provide(new Get()));

        $report = new ContentHealthReport(new \DateTimeImmutable(), [], [], ['/component/dummy_components/1']);
        $container->get(ContentHealthReportRepository::class)->save($report);

        self::assertSame(['/component/dummy_components/1'], $provider->provide(new Get())?->components);
    }

    public function test_the_handler_class_is_the_one_registered(): void
    {
        self::assertSame(CheckContentHealthHandler::class, $this->loadContainer()->getDefinition(self::HANDLER_ID)->getClass());
    }

    public function test_the_scan_command_is_registered_under_its_name_and_the_scan_orphaned_and_clean_orphaned_aliases(): void
    {
        $definition = $this->loadContainer()->getDefinition('silverback.api_components.command.check_content_health');

        self::assertSame(CheckContentHealthCommand::class, $definition->getClass());
        self::assertFalse($definition->isAutoconfigured());
        self::assertSame(
            [['command' => 'silverback:api-components:check-content-health'], ['command' => 'silverback:api-components:scan-orphaned'], ['command' => 'silverback:api-components:clean-orphaned']],
            $definition->getTag('console.command')
        );
        self::assertSame([self::HANDLER_ID, self::NOTIFIER_ID], array_map('strval', $definition->getArguments()));
    }

    public function test_the_scan_command_stores_the_report_and_prints_the_counts_per_kind(): void
    {
        $container = $this->loadContainer();
        $container->set(self::DETECTOR_ID, $this->detectorReturning(['/_/component_groups/1', '/_/component_groups/2']));
        $tester = new CommandTester($container->get(CheckContentHealthCommand::class));

        self::assertSame(0, $tester->execute([]));

        self::assertSame("Component groups: 2\nComponent positions: 0\nComponents: 0\n", $tester->getDisplay());
        self::assertSame(['/_/component_groups/1', '/_/component_groups/2'], $container->get(ContentHealthReportRepository::class)->fetch()?->componentGroups);
    }

    public function test_the_scan_command_lists_the_iris_when_verbose(): void
    {
        $container = $this->loadContainer();
        $container->set(self::DETECTOR_ID, $this->detectorReturning(['/_/component_groups/1']));
        $tester = new CommandTester($container->get(CheckContentHealthCommand::class));

        $tester->execute([], ['verbosity' => OutputInterface::VERBOSITY_VERBOSE]);

        self::assertSame("Component groups: 1\n  /_/component_groups/1\nComponent positions: 0\nComponents: 0\n", $tester->getDisplay());
    }

    public function test_the_scan_command_notifies_on_a_change_and_says_so(): void
    {
        $container = $this->loadContainer();
        $container->set(self::DETECTOR_ID, $this->detectorReturning(['/_/component_groups/1']));
        $notifier = $this->createMock(ContentOrphanNotifier::class);
        $notifier->expects(self::once())
            ->method('notify')
            ->with(self::callback(static fn (ContentOrphanReportChange $change) => null === $change->baseline && ['/_/component_groups/1'] === $change->report->componentGroups))
            ->willReturn(ContentOrphanNotificationResult::Sent);
        $container->set(self::NOTIFIER_ID, $notifier);
        $tester = new CommandTester($container->get(CheckContentHealthCommand::class));

        self::assertSame(0, $tester->execute([]));

        self::assertStringEndsWith("Components: 0\nThe report has changed: a notification was sent.\n", $tester->getDisplay());
    }

    public function test_the_scan_command_compares_with_the_last_alert_not_the_stored_report(): void
    {
        $container = $this->loadContainer();
        $store = $container->get(ContentHealthReportRepository::class);
        $store->markNotified(new ContentHealthReport(new \DateTimeImmutable(), ['/_/component_groups/9']));
        $store->save(new ContentHealthReport(new \DateTimeImmutable(), ['/_/component_groups/8']));
        $container->set(self::DETECTOR_ID, $this->detectorReturning(['/_/component_groups/1']));
        $notifier = $this->createMock(ContentOrphanNotifier::class);
        $notifier->expects(self::once())
            ->method('notify')
            ->with(self::callback(static fn (ContentOrphanReportChange $change) => ['/_/component_groups/9'] === $change->baseline?->componentGroups))
            ->willReturn(ContentOrphanNotificationResult::Unchanged);
        $container->set(self::NOTIFIER_ID, $notifier);
        $tester = new CommandTester($container->get(CheckContentHealthCommand::class));

        self::assertSame(0, $tester->execute([]));

        self::assertStringEndsWith("Components: 0\nThe report has not changed: no notification was sent.\n", $tester->getDisplay());
        self::assertSame(['/_/component_groups/1'], $store->fetchNotified()?->componentGroups);
    }

    public function test_a_sent_notification_advances_the_last_alert(): void
    {
        $container = $this->loadContainer();
        $container->set(self::DETECTOR_ID, $this->detectorReturning(['/_/component_groups/1']));
        $notifier = $this->createStub(ContentOrphanNotifier::class);
        $notifier->method('notify')->willReturn(ContentOrphanNotificationResult::Sent);
        $container->set(self::NOTIFIER_ID, $notifier);

        (new CommandTester($container->get(CheckContentHealthCommand::class)))->execute([]);

        self::assertSame(['/_/component_groups/1'], $container->get(ContentHealthReportRepository::class)->fetchNotified()?->componentGroups);
    }

    public function test_no_notify_leaves_the_last_alert_alone(): void
    {
        $container = $this->loadContainer();
        $store = $container->get(ContentHealthReportRepository::class);
        $store->markNotified(new ContentHealthReport(new \DateTimeImmutable(), ['/_/component_groups/9']));
        $container->set(self::DETECTOR_ID, $this->detectorReturning(['/_/component_groups/1']));
        $notifier = $this->createMock(ContentOrphanNotifier::class);
        $notifier->expects(self::never())->method('notify');
        $container->set(self::NOTIFIER_ID, $notifier);

        (new CommandTester($container->get(CheckContentHealthCommand::class)))->execute(['--no-notify' => true]);

        self::assertSame(['/_/component_groups/9'], $store->fetchNotified()?->componentGroups);
        self::assertSame(['/_/component_groups/1'], $store->fetch()?->componentGroups);
    }

    public function test_a_failed_notification_is_reported_but_the_command_succeeds_and_keeps_the_report(): void
    {
        $container = $this->loadContainer();
        $container->set(self::DETECTOR_ID, $this->detectorReturning(['/_/component_groups/1']));
        $notifier = $this->createStub(ContentOrphanNotifier::class);
        $notifier->method('notify')->willReturn(ContentOrphanNotificationResult::Failed);
        $container->set(self::NOTIFIER_ID, $notifier);
        $tester = new CommandTester($container->get(CheckContentHealthCommand::class));

        self::assertSame(0, $tester->execute([]));

        self::assertStringEndsWith("Components: 0\nThe report has changed, but the notification could not be sent. The error has been logged.\n", $tester->getDisplay());
        self::assertSame(['/_/component_groups/1'], $container->get(ContentHealthReportRepository::class)->fetch()?->componentGroups);
    }

    public function test_the_scan_command_says_nothing_about_notifications_when_no_recipients_are_configured(): void
    {
        $container = $this->loadContainer();
        $container->set(self::DETECTOR_ID, $this->detectorReturning([]));
        $notifier = $this->createStub(ContentOrphanNotifier::class);
        $notifier->method('notify')->willReturn(ContentOrphanNotificationResult::NoRecipients);
        $container->set(self::NOTIFIER_ID, $notifier);
        $tester = new CommandTester($container->get(CheckContentHealthCommand::class));

        $tester->execute([]);

        self::assertSame("Component groups: 0\nComponent positions: 0\nComponents: 0\n", $tester->getDisplay());
    }

    public function test_the_scan_command_does_not_notify_with_no_notify(): void
    {
        $container = $this->loadContainer();
        $container->set(self::DETECTOR_ID, $this->detectorReturning(['/_/component_groups/1']));
        $notifier = $this->createMock(ContentOrphanNotifier::class);
        $notifier->expects(self::never())->method('notify');
        $container->set(self::NOTIFIER_ID, $notifier);
        $tester = new CommandTester($container->get(CheckContentHealthCommand::class));

        self::assertSame(0, $tester->execute(['--no-notify' => true]));

        self::assertSame("Component groups: 1\nComponent positions: 0\nComponents: 0\n", $tester->getDisplay());
        self::assertSame(['/_/component_groups/1'], $container->get(ContentHealthReportRepository::class)->fetch()?->componentGroups);
    }

    public function test_the_http_scan_and_the_deletion_refresh_never_notify(): void
    {
        $container = $this->loadContainer();
        $container->set(self::DETECTOR_ID, $this->detectorReturning(['/_/component_groups/1']));
        $notifier = $this->createMock(ContentOrphanNotifier::class);
        $notifier->expects(self::never())->method('notify');
        $container->set(self::NOTIFIER_ID, $notifier);
        $deleter = $this->createStub(ContentOrphanDeleter::class);
        $deleter->method('delete')->willReturn(new ContentOrphanDeletion());
        $container->set('silverback.api_components.health_check.content.deleter', $deleter);
        $request = new ContentOrphanDeletion();
        $request->all = true;

        $container->get(ContentHealthScanStateProcessor::class)->process(null, new Post());
        $container->get(ContentOrphanDeletionStateProcessor::class)->process($request, new Post());

        self::assertSame(['/_/component_groups/1'], $container->get(ContentHealthReportRepository::class)->fetch()?->componentGroups);
    }

    public function test_the_deletion_processor_keeps_its_class_name_as_service_id_and_is_wired_explicitly(): void
    {
        $container = $this->loadContainer();
        $definition = $container->getDefinition(ContentOrphanDeletionStateProcessor::class);

        self::assertTrue($definition->hasTag('api_platform.state_processor'));
        self::assertFalse($definition->isAutoconfigured());
        self::assertSame(['silverback.api_components.health_check.content.deleter', self::HANDLER_ID], array_map('strval', $definition->getArguments()));
        self::assertSame(ContentOrphanDeletionStateProcessor::class, (string) $container->getAlias('silverback.api_components.api_platform.state_processor.content_orphan_deletion'));
    }

    public function test_the_deleter_is_wired_explicitly(): void
    {
        $container = $this->loadContainer();
        $definition = $container->getDefinition('silverback.api_components.health_check.content.deleter');

        self::assertSame(ContentOrphanDeleter::class, $definition->getClass());
        self::assertFalse($definition->isAutoconfigured());
        self::assertSame(
            [ManagerRegistry::class, self::DETECTOR_ID, 'silverback.helper.orphaned_resource_helper', IriConverterInterface::class, 'silverback.api_components.change_history.requested_deletions'],
            array_map('strval', $definition->getArguments())
        );
        self::assertSame('silverback.api_components.health_check.content.deleter', (string) $container->getAlias(ContentOrphanDeleter::class));
    }

    public function test_the_deletion_processor_deletes_the_selection_then_refreshes_the_stored_report(): void
    {
        $container = $this->loadContainer();
        $container->set(self::DETECTOR_ID, $this->detectorReturning(['/_/component_groups/3']));
        $result = new ContentOrphanDeletion(['componentGroups' => ['/_/component_groups/1'], 'componentPositions' => [], 'components' => []]);
        $deleter = $this->createMock(ContentOrphanDeleter::class);
        $deleter->expects(self::once())->method('delete')->with(['/_/component_groups/1'])->willReturn($result);
        $container->set('silverback.api_components.health_check.content.deleter', $deleter);
        $request = new ContentOrphanDeletion();
        $request->iris = ['/_/component_groups/1'];

        self::assertSame($result, $container->get(ContentOrphanDeletionStateProcessor::class)->process($request, new Post()));
        self::assertSame(['/_/component_groups/3'], $container->get(ContentHealthReportRepository::class)->fetch()?->componentGroups);
    }

    public function test_the_deletion_processor_deletes_every_orphan_when_all_is_requested(): void
    {
        $container = $this->loadContainer();
        $container->set(self::DETECTOR_ID, $this->detectorReturning([]));
        $deleter = $this->createMock(ContentOrphanDeleter::class);
        $deleter->expects(self::once())->method('delete')->with(null)->willReturn(new ContentOrphanDeletion());
        $container->set('silverback.api_components.health_check.content.deleter', $deleter);
        $request = new ContentOrphanDeletion();
        $request->all = true;
        $request->iris = ['/ignored'];

        $container->get(ContentOrphanDeletionStateProcessor::class)->process($request, new Post());
    }

    public function test_the_deletion_processor_refuses_anything_but_a_deletion_request(): void
    {
        $container = $this->loadContainer();
        $container->set('silverback.api_components.health_check.content.deleter', $this->createStub(ContentOrphanDeleter::class));

        $this->expectException(\InvalidArgumentException::class);
        $container->get(ContentOrphanDeletionStateProcessor::class)->process(null, new Post());
    }

    /**
     * @param list<string> $componentGroups
     */
    private function detectorReturning(array $componentGroups): ContentOrphanScanner
    {
        $detector = $this->createStub(ContentOrphanScanner::class);
        $detector->method('detect')->willReturn(new ContentHealthReport(new \DateTimeImmutable(), $componentGroups));

        return $detector;
    }

    private function loadContainer(bool $withTestDoubles = true): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $loader = new PhpFileLoader($container, new FileLocator(__DIR__ . '/../../src/Resources/config'));
        $loader->load('services_health_check.php');
        (new ResolveClassPass())->process($container);
        if ($withTestDoubles) {
            $container->set(self::STORE_ID, new InMemoryContentHealthReportRepository());
            $notifier = $this->createStub(ContentOrphanNotifier::class);
            $notifier->method('notify')->willReturn(ContentOrphanNotificationResult::NoRecipients);
            $container->set(self::NOTIFIER_ID, $notifier);
        }

        return $container;
    }
}
