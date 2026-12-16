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

use Cwa\ApiBundle\Action\Privacy\PersonalDataExportAction;
use Cwa\ApiBundle\Action\Privacy\UserDeletionAction;
use Cwa\ApiBundle\Action\Session\SignOutEverywhereAction;
use Cwa\ApiBundle\Command\AuditLogPseudonymCommand;
use Cwa\ApiBundle\Command\UserForgetCommand;
use Cwa\ApiBundle\EventListener\Doctrine\IdleTimeoutRolesListener;
use Cwa\ApiBundle\EventListener\Privacy\UserDeletionListener;
use Cwa\ApiBundle\Helper\Privacy\PersonalDataExport;
use Cwa\ApiBundle\Helper\Privacy\PrivacyStepUp;
use Cwa\ApiBundle\Helper\Privacy\UserDeleter;
use Cwa\ApiBundle\Helper\Privacy\UserErasure;
use Cwa\ApiBundle\Helper\Session\CurrentSessionEnd;
use Cwa\ApiBundle\Helper\Session\IdleSessionGuard;
use Cwa\ApiBundle\Helper\Session\IdleTimeout;
use Cwa\ApiBundle\Helper\Session\IdleTimeoutSiteSetting;
use Cwa\ApiBundle\Helper\Session\SessionMaxAge;
use Cwa\ApiBundle\Helper\Session\SignOutEverywhere;
use Cwa\ApiBundle\Repository\User\UserRepositoryInterface;
use Cwa\ApiBundle\Security\EventListener\SessionLivenessListener;
use Cwa\ApiBundle\Validator\Constraints\AllowedIdleTimeoutValidator;
use Doctrine\ORM\Events as DoctrineEvents;
use Lexik\Bundle\JWTAuthenticationBundle\Events;

return static function (ContainerConfigurator $configurator): void {
    $services = $configurator->services();
    $id = 'silverback.api_components.session.';

    $services->set($id . 'idle_timeout_site_setting', IdleTimeoutSiteSetting::class)
        ->args([service('silverback.doctrine.repository.site_config_parameter')])
        ->tag('kernel.reset', ['method' => 'reset']);
    $services->alias(IdleTimeoutSiteSetting::class, $id . 'idle_timeout_site_setting');

    $services->set($id . 'idle_timeout', IdleTimeout::class)
        ->args([service('security.role_hierarchy'), IdleTimeout::DEFAULT_MINUTES, IdleTimeout::DEFAULT_ROLES, service($id . 'idle_timeout_site_setting')]);
    $services->alias(IdleTimeout::class, $id . 'idle_timeout');

    $services->set($id . 'max_age', SessionMaxAge::class)
        ->args([SessionMaxAge::DEFAULT_DAYS]);

    $services->set($id . 'current_session_end', CurrentSessionEnd::class)
        ->args([service('security.token_storage'), '', service($id . 'max_age')])
        ->tag('kernel.reset', ['method' => 'reset']);

    $services->set($id . 'idle_session_guard', IdleSessionGuard::class)
        ->args(['', service($id . 'idle_timeout'), service('clock'), service('silverback.api_components.audit_log'), service($id . 'max_age')]);
    $services->alias(IdleSessionGuard::class, $id . 'idle_session_guard');

    $services->set($id . 'idle_timeout_roles_listener', IdleTimeoutRolesListener::class)
        ->args([service($id . 'idle_timeout')])
        ->autoconfigure(false)
        ->tag('doctrine.event_listener', ['event' => DoctrineEvents::onFlush]);

    $services->set($id . 'liveness_listener', SessionLivenessListener::class)
        ->args(['', service('request_stack'), service($id . 'idle_session_guard'), service($id . 'current_session_end')])
        ->tag('kernel.event_listener', ['event' => Events::JWT_AUTHENTICATED, 'method' => 'onJWTAuthenticated']);

    $services->set($id . 'sign_out_everywhere', SignOutEverywhere::class)
        ->args([
            '',
            service('silverback.api_components.two_factor.store'),
            service('silverback.api_components.audit_log'),
            service('silverback.api_components.mcp.sign_in.connections')->nullOnInvalid(),
        ]);
    $services->alias(SignOutEverywhere::class, $id . 'sign_out_everywhere');

    $services->set(SignOutEverywhereAction::class)
        ->args([
            service('silverback.api_components.two_factor.requests'),
            service('security.authorization_checker'),
            service($id . 'sign_out_everywhere'),
            '',
            service('silverback.api_components.mercure.authorization'),
            service('silverback.api_components.two_factor.cookies'),
            service('silverback.api_components.sso.proof')->nullOnInvalid(),
        ])
        ->public()
        ->tag('controller.service_arguments');

    $services->set('silverback.api_components.privacy.export', PersonalDataExport::class)
        ->args([
            service('doctrine.orm.entity_manager'),
            service('api_platform.iri_converter'),
            service('silverback.api_components.audit_log.reader'),
            service('security.role_hierarchy'),
            service($id . 'idle_timeout'),
            null,
            service('silverback.api_components.repository.change_history_entry')->nullOnInvalid(),
            service('silverback.api_components.mcp.sign_in.connections')->nullOnInvalid(),
            service('silverback.api_components.mcp.sign_in.allowed_hosts')->nullOnInvalid(),
        ]);
    $services->alias(PersonalDataExport::class, 'silverback.api_components.privacy.export');

    $services->set(PersonalDataExportAction::class)
        ->args([
            service('silverback.api_components.two_factor.requests'),
            service('security.authorization_checker'),
            service('silverback.api_components.privacy.export'),
            service('silverback.api_components.audit_log'),
            service('silverback.api_components.privacy.step_up'),
        ])
        ->public()
        ->tag('controller.service_arguments');

    $services->set('silverback.api_components.privacy.step_up', PrivacyStepUp::class)
        ->args([service('silverback.api_components.two_factor.requests'), service('silverback.api_components.two_factor.step_up')]);

    $services->set('silverback.api_components.privacy.erasure', UserErasure::class)
        ->args([
            service('silverback.api_components.repository.audit_log_entry'),
            service('silverback.api_components.audit_log'),
            service('api_platform.iri_converter'),
            null,
            param('kernel.secret'),
            service('silverback.api_components.repository.change_history_entry')->nullOnInvalid(),
        ]);
    $services->alias(UserErasure::class, 'silverback.api_components.privacy.erasure');

    $services->set('silverback.api_components.privacy.deleter', UserDeleter::class)
        ->args([
            service('doctrine.orm.entity_manager'),
            service('silverback.api_components.helper.user.active_super_admins'),
            service($id . 'sign_out_everywhere'),
        ]);
    $services->alias(UserDeleter::class, 'silverback.api_components.privacy.deleter');

    $services->set('silverback.api_components.privacy.deletion_listener', UserDeletionListener::class)
        ->args([service('silverback.api_components.privacy.erasure'), service('silverback.api_components.audit_log')])
        ->tag('doctrine.event_listener', ['event' => DoctrineEvents::onFlush])
        ->tag('doctrine.event_listener', ['event' => DoctrineEvents::postFlush, 'priority' => -10])
        ->tag('kernel.reset', ['method' => 'reset']);

    $services->set(UserDeletionAction::class)
        ->args([
            service('silverback.api_components.two_factor.requests'),
            service('security.authorization_checker'),
            service('silverback.api_components.privacy.step_up'),
            service('silverback.api_components.privacy.deleter'),
            service('silverback.api_components.privacy.erasure'),
            service('silverback.api_components.audit_log'),
            service('silverback.api_components.two_factor.cookies'),
            '',
            true,
            service('silverback.api_components.mercure.authorization'),
            service('silverback.api_components.sso.proof')->nullOnInvalid(),
        ])
        ->public()
        ->tag('controller.service_arguments');

    $services->set('silverback.api_components.command.user_forget', UserForgetCommand::class)
        ->args([
            service(UserRepositoryInterface::class),
            service('doctrine.orm.entity_manager'),
            null,
            service('silverback.api_components.privacy.deleter'),
            service('silverback.api_components.privacy.erasure'),
            service('silverback.api_components.audit_log'),
        ])
        ->tag('console.command', ['command' => UserForgetCommand::NAME]);

    $services->set('silverback.api_components.command.audit_log_pseudonym', AuditLogPseudonymCommand::class)
        ->args([service('silverback.api_components.privacy.erasure')])
        ->tag('console.command', ['command' => AuditLogPseudonymCommand::NAME]);

    $services->set('silverback.api_components.validator.allowed_idle_timeout', AllowedIdleTimeoutValidator::class)
        ->args([service('doctrine'), service('security.token_storage'), service($id . 'idle_timeout')])
        ->tag('validator.constraint_validator');
    $services->alias(AllowedIdleTimeoutValidator::class, 'silverback.api_components.validator.allowed_idle_timeout');
};
