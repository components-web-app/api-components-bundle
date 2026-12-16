<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use ApiPlatform\Metadata\IriConverterInterface;
use Doctrine\ORM\Events;
use Lexik\Bundle\JWTAuthenticationBundle\Events as JwtEvents;
use Silverback\ApiComponentsBundle\Action\AuditLog\AuditLogAction;
use Silverback\ApiComponentsBundle\Command\PurgeAuditLogCommand;
use Silverback\ApiComponentsBundle\EventListener\AuditLog\AccountAuditListener;
use Silverback\ApiComponentsBundle\Factory\AuditLog\AuditLogAlertEmailFactory;
use Silverback\ApiComponentsBundle\Helper\AuditLog\Alert\AuditLogAlerter;
use Silverback\ApiComponentsBundle\Helper\AuditLog\Alert\AuditLogAlertMailer;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLog;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLogDispatcher;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLogPurger;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLogReader;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLogWriter;
use Silverback\ApiComponentsBundle\Helper\AuditLog\Forwarding\AuditLogForwarder;
use Silverback\ApiComponentsBundle\Helper\RefererUrlResolver;
use Silverback\ApiComponentsBundle\Repository\AuditLog\AuditLogEntryRepository;
use Silverback\ApiComponentsBundle\Repository\User\UserRepositoryInterface;
use Silverback\ApiComponentsBundle\Security\ClientAddressResolverInterface;
use Silverback\ApiComponentsBundle\Security\EventListener\AccessDeniedAuditListener;
use Silverback\ApiComponentsBundle\Security\EventListener\ImpersonationAuditListener;
use Silverback\ApiComponentsBundle\Security\EventListener\SignInAuditListener;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;
use Symfony\Component\Security\Http\Event\LogoutEvent;
use Symfony\Component\Security\Http\SecurityEvents;

return static function (ContainerConfigurator $configurator) {
    $services = $configurator->services()->defaults()->autoconfigure(false);
    $id = 'silverback.api_components.audit_log.';

    $services->set('silverback.api_components.repository.audit_log_entry', AuditLogEntryRepository::class)
        ->args([service('doctrine')])
        ->tag('doctrine.repository_service');
    $services->alias(AuditLogEntryRepository::class, 'silverback.api_components.repository.audit_log_entry');
    $services->set($id . 'writer', AuditLogWriter::class)
        ->args([service('silverback.api_components.repository.audit_log_entry'), service('clock'), service('logger')->nullOnInvalid()]);
    $services->set('silverback.api_components.audit_log', AuditLog::class)
        ->args([
            service($id . 'writer'),
            service('security.token_storage'),
            service('request_stack'),
            service(ClientAddressResolverInterface::SERVICE_ID),
            service(IriConverterInterface::class),
            param('kernel.secret'),
            service($id . 'dispatcher'),
        ]);
    $services->alias(AuditLog::class, 'silverback.api_components.audit_log');
    $services->set($id . 'forwarder', AuditLogForwarder::class)
        ->args([service('logger')->nullOnInvalid(), service('monolog.logger')->nullOnInvalid()])
        ->tag('monolog.logger', ['channel' => AuditLogForwarder::CHANNEL]);
    $services->set($id . 'alert_email_factory', AuditLogAlertEmailFactory::class)
        ->args([service('twig'), AuditLogAlertEmailFactory::DEFAULT_SUBJECT, []]);
    $services->alias(AuditLogAlertEmailFactory::class, $id . 'alert_email_factory');
    $services->set($id . 'alert_mailer', AuditLogAlertMailer::class)
        ->args([
            service(MailerInterface::class),
            service($id . 'alert_email_factory'),
            service(RefererUrlResolver::class),
            service(UserRepositoryInterface::class),
            service('security.role_hierarchy'),
            null,
            AuditLogAlertMailer::DEFAULT_ADMIN_PAGE_PATH,
            service('logger')->nullOnInvalid(),
        ]);
    $services->set($id . 'alerter', AuditLogAlerter::class)
        ->args([
            service('silverback.api_components.security.attempt_counter'),
            service('security.role_hierarchy'),
            service($id . 'alert_mailer'),
            [],
            service('logger')->nullOnInvalid(),
        ]);
    $services->set($id . 'dispatcher', AuditLogDispatcher::class)
        ->args([
            service('silverback.api_components.repository.audit_log_entry'),
            service($id . 'reader'),
            service($id . 'forwarder'),
            service($id . 'alerter'),
            service('logger')->nullOnInvalid(),
        ])
        ->tag('kernel.event_listener', ['event' => KernelEvents::TERMINATE, 'method' => 'dispatch'])
        ->tag('kernel.event_listener', ['event' => ConsoleEvents::TERMINATE, 'method' => 'dispatch'])
        ->tag('kernel.event_listener', ['event' => WorkerMessageHandledEvent::class, 'method' => 'dispatch'])
        ->tag('kernel.event_listener', ['event' => WorkerMessageFailedEvent::class, 'method' => 'dispatch'])
        ->tag('kernel.reset', ['method' => 'reset']);
    $services->alias(AuditLogDispatcher::class, $id . 'dispatcher');
    $services->set($id . 'reader', AuditLogReader::class)
        ->args([service('silverback.api_components.repository.audit_log_entry'), service(IriConverterInterface::class), null]);
    $services->set($id . 'purger', AuditLogPurger::class)
        ->args([service('silverback.api_components.repository.audit_log_entry'), service('clock'), null, null]);
    $services->set('silverback.api_components.command.purge_audit_log', PurgeAuditLogCommand::class)
        ->args([service($id . 'purger')])
        ->tag('console.command', ['command' => PurgeAuditLogCommand::NAME]);
    $services->set(AuditLogAction::class)
        ->args([service($id . 'reader'), service('security.authorization_checker'), service('router')])
        ->tag('controller.service_arguments');
    $services->set($id . 'account_listener', AccountAuditListener::class)
        ->args([
            service('silverback.api_components.audit_log'),
            service('security.token_storage'),
            service('silverback.api_components.event_listener.console.fixture_load')->nullOnInvalid(),
        ])
        ->tag('doctrine.event_listener', ['event' => Events::onFlush])
        ->tag('doctrine.event_listener', ['event' => Events::postFlush])
        ->tag('kernel.reset', ['method' => 'reset']);
    $services->set($id . 'sign_in_listener', SignInAuditListener::class)
        ->args([service('silverback.api_components.audit_log'), service('request_stack')])
        ->tag('kernel.event_listener', ['event' => JwtEvents::AUTHENTICATION_SUCCESS, 'method' => 'onAuthenticationSuccess'])
        ->tag('kernel.event_listener', ['event' => LoginFailureEvent::class, 'method' => 'onLoginFailure'])
        ->tag('kernel.event_listener', ['event' => LogoutEvent::class, 'method' => 'onLogout', 'priority' => 64]);

    $services->set($id . 'access_denied_listener', AccessDeniedAuditListener::class)
        ->args([
            service('silverback.api_components.audit_log'),
            service('security.token_storage'),
            service(ClientAddressResolverInterface::SERVICE_ID),
            service('silverback.api_components.security.attempt_counter'),
        ])
        ->tag('kernel.event_listener', ['event' => KernelEvents::RESPONSE, 'method' => 'onKernelResponse'])
        ->tag('kernel.event_listener', ['event' => LoginFailureEvent::class, 'method' => 'onLoginFailure']);

    $services->set($id . 'impersonation_listener', ImpersonationAuditListener::class)
        ->args([service('silverback.api_components.audit_log'), service('security.token_storage'), service('silverback.api_components.security.attempt_counter'), 15])
        ->tag('kernel.event_listener', ['event' => SecurityEvents::SWITCH_USER, 'method' => 'onSwitchUser']);
};
