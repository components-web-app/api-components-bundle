<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use ApiPlatform\Metadata\IriConverterInterface;
use Cwa\ApiBundle\Action\AuditLog\AuditLogAction;
use Cwa\ApiBundle\Action\AuditLog\AuditLogCountsAction;
use Cwa\ApiBundle\Action\AuditLog\AuditLogExportAction;
use Cwa\ApiBundle\Action\AuditLog\AuditLogRequests;
use Cwa\ApiBundle\Command\PurgeAuditLogCommand;
use Cwa\ApiBundle\DataProcessor\StateProcessor\RealtimeEventStateProcessor;
use Cwa\ApiBundle\EventListener\AuditLog\AccountAuditListener;
use Cwa\ApiBundle\Factory\AuditLog\AuditLogAlertEmailFactory;
use Cwa\ApiBundle\Helper\AuditLog\Alert\AuditLogAlerter;
use Cwa\ApiBundle\Helper\AuditLog\Alert\AuditLogAlertMailer;
use Cwa\ApiBundle\Helper\AuditLog\AuditLog;
use Cwa\ApiBundle\Helper\AuditLog\AuditLogCounter;
use Cwa\ApiBundle\Helper\AuditLog\AuditLogCsv;
use Cwa\ApiBundle\Helper\AuditLog\AuditLogDispatcher;
use Cwa\ApiBundle\Helper\AuditLog\AuditLogPurger;
use Cwa\ApiBundle\Helper\AuditLog\AuditLogQuery;
use Cwa\ApiBundle\Helper\AuditLog\AuditLogReader;
use Cwa\ApiBundle\Helper\AuditLog\AuditLogUpdatePublisher;
use Cwa\ApiBundle\Helper\AuditLog\AuditLogWriter;
use Cwa\ApiBundle\Helper\AuditLog\Forwarding\AuditLogForwarder;
use Cwa\ApiBundle\Helper\RefererUrlResolver;
use Cwa\ApiBundle\Mercure\MercureAuthorization;
use Cwa\ApiBundle\Repository\AuditLog\AuditLogEntryRepository;
use Cwa\ApiBundle\Repository\User\UserRepositoryInterface;
use Cwa\ApiBundle\Security\ClientAddressResolverInterface;
use Cwa\ApiBundle\Security\EventListener\AccessDeniedAuditListener;
use Cwa\ApiBundle\Security\EventListener\ImpersonationAuditListener;
use Cwa\ApiBundle\Security\EventListener\SignInAuditListener;
use Doctrine\ORM\Events;
use Lexik\Bundle\JWTAuthenticationBundle\Events as JwtEvents;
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
    $id = 'cwa_api.audit_log.';

    $services->set(AuditLogEntryRepository::class)
        ->args([service('doctrine')])
        ->tag('doctrine.repository_service');
    $services->alias('cwa_api.repository.audit_log_entry', AuditLogEntryRepository::class);
    $services->set($id . 'writer', AuditLogWriter::class)
        ->args([service('cwa_api.repository.audit_log_entry'), service('clock'), service('logger')->nullOnInvalid()]);
    $services->set('cwa_api.audit_log', AuditLog::class)
        ->args([
            service($id . 'writer'),
            service('security.token_storage'),
            service('request_stack'),
            service(ClientAddressResolverInterface::SERVICE_ID),
            service(IriConverterInterface::class),
            param('kernel.secret'),
            service($id . 'dispatcher'),
        ]);
    $services->alias(AuditLog::class, 'cwa_api.audit_log');
    $services->set($id . 'forwarder', AuditLogForwarder::class)
        ->args([service('logger')->nullOnInvalid(), service('monolog.logger')->nullOnInvalid()])
        ->tag('monolog.logger', ['channel' => AuditLogForwarder::CHANNEL]);
    $services->set($id . 'alert_email_factory', AuditLogAlertEmailFactory::class)
        ->args(['$twig' => service('twig'), '$subject' => abstract_arg('audit_log.alerts.subject'), '$context' => abstract_arg('the email context')]);
    $services->alias(AuditLogAlertEmailFactory::class, $id . 'alert_email_factory');
    $services->set($id . 'alert_mailer', AuditLogAlertMailer::class)
        ->args([
            '$mailer' => service(MailerInterface::class),
            '$emailFactory' => service($id . 'alert_email_factory'),
            '$urlResolver' => service(RefererUrlResolver::class),
            '$userRepository' => service(UserRepositoryInterface::class),
            '$roleHierarchy' => service('security.role_hierarchy'),
            '$recipients' => abstract_arg('audit_log.alerts.recipients'),
            '$adminPagePath' => abstract_arg('audit_log.alerts.admin_page_path'),
            '$logger' => service('logger')->nullOnInvalid(),
        ]);
    $services->set($id . 'alerter', AuditLogAlerter::class)
        ->args([
            '$counter' => service('cwa_api.security.attempt_counter'),
            '$roleHierarchy' => service('security.role_hierarchy'),
            '$mailer' => service($id . 'alert_mailer'),
            '$rules' => abstract_arg('the audit_log.alerts rules'),
            '$logger' => service('logger')->nullOnInvalid(),
        ]);
    $services->set($id . 'dispatcher', AuditLogDispatcher::class)
        ->args([
            service('cwa_api.repository.audit_log_entry'),
            service($id . 'reader'),
            service($id . 'forwarder'),
            service($id . 'alerter'),
            service('logger')->nullOnInvalid(),
            service($id . 'update_publisher'),
        ])
        ->tag('kernel.event_listener', ['event' => KernelEvents::TERMINATE, 'method' => 'dispatch'])
        ->tag('kernel.event_listener', ['event' => ConsoleEvents::TERMINATE, 'method' => 'dispatch'])
        ->tag('kernel.event_listener', ['event' => WorkerMessageHandledEvent::class, 'method' => 'dispatch'])
        ->tag('kernel.event_listener', ['event' => WorkerMessageFailedEvent::class, 'method' => 'dispatch'])
        ->tag('kernel.reset', ['method' => 'reset']);
    $services->alias(AuditLogDispatcher::class, $id . 'dispatcher');
    $services->set($id . 'reader', AuditLogReader::class)
        ->args([
            '$store' => service('cwa_api.repository.audit_log_entry'),
            '$iriConverter' => service(IriConverterInterface::class),
            '$userClass' => abstract_arg('user.class_name'),
        ]);
    $services->set($id . 'purger', AuditLogPurger::class)
        ->args([
            '$store' => service('cwa_api.repository.audit_log_entry'),
            '$clock' => service('clock'),
            '$maxAgeDays' => abstract_arg('audit_log.max_age_days'),
            '$clientAddressMaxAgeDays' => abstract_arg('audit_log.client_address_max_age_days'),
        ]);
    $services->set('cwa_api.command.purge_audit_log', PurgeAuditLogCommand::class)
        ->args([service($id . 'purger')])
        ->tag('console.command', ['command' => PurgeAuditLogCommand::NAME]);
    $services->set(AuditLogAction::class)
        ->args([service($id . 'requests'), service($id . 'query'), service($id . 'reader'), service('router')])
        ->tag('controller.service_arguments');
    $services->set(AuditLogCountsAction::class)
        ->args([service($id . 'requests'), service($id . 'query'), service($id . 'counter'), service('router')])
        ->tag('controller.service_arguments');
    $services->set($id . 'update_publisher', AuditLogUpdatePublisher::class)
        ->args([
            service(MercureAuthorization::class),
            service(RealtimeEventStateProcessor::HUB_ID),
            service('cwa_api.security.attempt_counter'),
            service('logger')->nullOnInvalid(),
        ])
        ->lazy();
    $services->set($id . 'csv', AuditLogCsv::class)
        ->args([service($id . 'reader')]);
    $services->set(AuditLogExportAction::class)
        ->args([
            service($id . 'requests'),
            service('cwa_api.two_factor.requests'),
            service($id . 'query'),
            service('cwa_api.privacy.step_up'),
            service($id . 'csv'),
            service('cwa_api.audit_log'),
            service('clock'),
        ])
        ->tag('controller.service_arguments');
    $services->set($id . 'requests', AuditLogRequests::class)
        ->args([service('security.authorization_checker')]);
    $services->set($id . 'query', AuditLogQuery::class)
        ->args([service($id . 'reader')]);
    $services->set($id . 'counter', AuditLogCounter::class)
        ->args([service(AuditLogEntryRepository::class), service($id . 'reader'), service('clock')]);
    $services->set($id . 'account_listener', AccountAuditListener::class)
        ->args([
            service('cwa_api.audit_log'),
            service('security.token_storage'),
            service('cwa_api.event_listener.console.fixture_load')->nullOnInvalid(),
        ])
        ->tag('doctrine.event_listener', ['event' => Events::onFlush])
        ->tag('doctrine.event_listener', ['event' => Events::postFlush])
        ->tag('kernel.reset', ['method' => 'reset']);
    $services->set($id . 'sign_in_listener', SignInAuditListener::class)
        ->args([service('cwa_api.audit_log'), service('request_stack')])
        ->tag('kernel.event_listener', ['event' => JwtEvents::AUTHENTICATION_SUCCESS, 'method' => 'onAuthenticationSuccess'])
        ->tag('kernel.event_listener', ['event' => LoginFailureEvent::class, 'method' => 'onLoginFailure'])
        ->tag('kernel.event_listener', ['event' => LogoutEvent::class, 'method' => 'onLogout', 'priority' => 64]);

    $services->set($id . 'access_denied_listener', AccessDeniedAuditListener::class)
        ->args([
            service('cwa_api.audit_log'),
            service('security.token_storage'),
            service(ClientAddressResolverInterface::SERVICE_ID),
            service('cwa_api.security.attempt_counter'),
        ])
        ->tag('kernel.event_listener', ['event' => KernelEvents::RESPONSE, 'method' => 'onKernelResponse'])
        ->tag('kernel.event_listener', ['event' => LoginFailureEvent::class, 'method' => 'onLoginFailure']);

    $services->set($id . 'impersonation_listener', ImpersonationAuditListener::class)
        ->args([
            '$auditLog' => service('cwa_api.audit_log'),
            '$tokenStorage' => service('security.token_storage'),
            '$counter' => service('cwa_api.security.attempt_counter'),
            '$windowMinutes' => abstract_arg('audit_log.alerts.impersonation_started.window_minutes'),
        ])
        ->tag('kernel.event_listener', ['event' => SecurityEvents::SWITCH_USER, 'method' => 'onSwitchUser']);
};
