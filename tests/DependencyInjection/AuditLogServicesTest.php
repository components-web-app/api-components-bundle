<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\DependencyInjection;

use Cwa\ApiBundle\Factory\AuditLog\AuditLogAlertEmailFactory;
use Cwa\ApiBundle\Helper\AuditLog\Alert\AuditLogAlerter;
use Cwa\ApiBundle\Helper\AuditLog\Alert\AuditLogAlertMailer;
use Cwa\ApiBundle\Helper\AuditLog\AuditLogDispatcher;
use Cwa\ApiBundle\Helper\AuditLog\Forwarding\AuditLogForwarder;
use Cwa\ApiBundle\Security\EventListener\ImpersonationAuditListener;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\DependencyInjection\Argument\AbstractArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Security\Http\SecurityEvents;

final class AuditLogServicesTest extends TestCase
{
    private const string ID = 'cwa_api.audit_log.';

    public function test_the_forwarder_logs_on_the_cwa_audit_channel_and_its_failures_on_the_main_logger(): void
    {
        $definition = self::container()->getDefinition(self::ID . 'forwarder');

        self::assertSame(AuditLogForwarder::class, $definition->getClass());
        self::assertSame([['channel' => 'cwa_audit']], $definition->getTag('monolog.logger'));
        self::assertSame([['logger', ContainerInterface::NULL_ON_INVALID_REFERENCE], ['monolog.logger', ContainerInterface::NULL_ON_INVALID_REFERENCE]], array_map(static fn (Reference $reference): array => [(string) $reference, $reference->getInvalidBehavior()], $definition->getArguments()));
    }

    public function test_the_dispatcher_runs_after_a_response_a_command_and_a_message_and_is_cleared_on_reset(): void
    {
        $container = self::container();
        $definition = $container->getDefinition(self::ID . 'dispatcher');

        self::assertSame(AuditLogDispatcher::class, $definition->getClass());
        self::assertSame([
            ['event' => KernelEvents::TERMINATE, 'method' => 'dispatch'],
            ['event' => ConsoleEvents::TERMINATE, 'method' => 'dispatch'],
            ['event' => WorkerMessageHandledEvent::class, 'method' => 'dispatch'],
            ['event' => WorkerMessageFailedEvent::class, 'method' => 'dispatch'],
        ], $definition->getTag('kernel.event_listener'));
        self::assertSame([['method' => 'reset']], $definition->getTag('kernel.reset'));
        self::assertSame(['cwa_api.repository.audit_log_entry', self::ID . 'reader', self::ID . 'forwarder', self::ID . 'alerter', 'logger', 'cwa_api.audit_log.update_publisher'], array_map('strval', $definition->getArguments()));
        self::assertSame(self::ID . 'dispatcher', (string) $container->getAlias(AuditLogDispatcher::class));
        self::assertSame(self::ID . 'dispatcher', (string) $container->getDefinition('cwa_api.audit_log')->getArgument(6));
    }

    public function test_the_alerts_count_in_the_attempt_counter_and_send_through_the_mailer(): void
    {
        $container = self::container();
        $alerter = $container->getDefinition(self::ID . 'alerter');
        $mailer = $container->getDefinition(self::ID . 'alert_mailer');
        $factory = $container->getDefinition(self::ID . 'alert_email_factory');

        self::assertSame(AuditLogAlerter::class, $alerter->getClass());
        self::assertSame(['cwa_api.security.attempt_counter', 'security.role_hierarchy', self::ID . 'alert_mailer'], array_map('strval', [$alerter->getArgument('$counter'), $alerter->getArgument('$roleHierarchy'), $alerter->getArgument('$mailer')]));
        self::assertSame(AuditLogAlertMailer::class, $mailer->getClass());
        self::assertContainsOnlyInstancesOf(AbstractArgument::class, [$mailer->getArgument('$recipients'), $mailer->getArgument('$adminPagePath')]);
        self::assertSame(AuditLogAlertEmailFactory::class, $factory->getClass());
        self::assertSame('twig', (string) $factory->getArgument('$twig'));
        self::assertContainsOnlyInstancesOf(AbstractArgument::class, [$factory->getArgument('$subject'), $factory->getArgument('$context')]);
    }

    public function test_impersonation_is_counted_in_the_attempt_counter_on_the_switch_user_event(): void
    {
        $listener = self::container()->getDefinition(self::ID . 'impersonation_listener');

        self::assertSame(ImpersonationAuditListener::class, $listener->getClass());
        self::assertSame(['cwa_api.audit_log', 'security.token_storage', 'cwa_api.security.attempt_counter'], array_map('strval', [$listener->getArgument('$auditLog'), $listener->getArgument('$tokenStorage'), $listener->getArgument('$counter')]));
        self::assertInstanceOf(AbstractArgument::class, $listener->getArgument('$windowMinutes'));
        self::assertSame([['event' => SecurityEvents::SWITCH_USER, 'method' => 'onSwitchUser']], $listener->getTag('kernel.event_listener'));
    }

    private static function container(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        new PhpFileLoader($container, new FileLocator(__DIR__ . '/../../src/Resources/config'))->load('services_audit_log.php');

        return $container;
    }
}
