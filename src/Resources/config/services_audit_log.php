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
use Silverback\ApiComponentsBundle\AuditLog\Action\AuditLogAction;
use Silverback\ApiComponentsBundle\AuditLog\AuditLog;
use Silverback\ApiComponentsBundle\AuditLog\AuditLogPurger;
use Silverback\ApiComponentsBundle\AuditLog\AuditLogReader;
use Silverback\ApiComponentsBundle\AuditLog\AuditLogWriter;
use Silverback\ApiComponentsBundle\AuditLog\EventListener\AccountAuditListener;
use Silverback\ApiComponentsBundle\AuditLog\EventListener\SignInAuditListener;
use Silverback\ApiComponentsBundle\Command\PurgeAuditLogCommand;
use Silverback\ApiComponentsBundle\Security\ClientAddressResolverInterface;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;
use Symfony\Component\Security\Http\Event\LogoutEvent;

return static function (ContainerConfigurator $configurator) {
    $services = $configurator->services()->defaults()->autoconfigure(false);
    $id = 'silverback.api_components.audit_log.';

    $services->set($id . 'writer', AuditLogWriter::class)
        ->args([service('doctrine'), service('clock'), service('logger')->nullOnInvalid()]);
    $services->set('silverback.api_components.audit_log', AuditLog::class)
        ->args([
            service($id . 'writer'),
            service('security.token_storage'),
            service('request_stack'),
            service(ClientAddressResolverInterface::SERVICE_ID),
            service(IriConverterInterface::class),
            param('kernel.secret'),
        ]);
    $services->alias(AuditLog::class, 'silverback.api_components.audit_log');
    $services->set($id . 'reader', AuditLogReader::class)
        ->args([service($id . 'writer'), service(IriConverterInterface::class), null]);
    $services->set($id . 'purger', AuditLogPurger::class)
        ->args([service($id . 'writer'), service('clock'), null, null]);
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
};
