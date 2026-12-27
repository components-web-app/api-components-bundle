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
    $id = 'cwa_api.session.';

    $services->set($id . 'idle_timeout_site_setting', IdleTimeoutSiteSetting::class)
        ->args([service('cwa_api.doctrine.repository.site_config_parameter')])
        ->tag('kernel.reset', ['method' => 'reset']);
    $services->alias(IdleTimeoutSiteSetting::class, $id . 'idle_timeout_site_setting');

    $services->set($id . 'idle_timeout', IdleTimeout::class)
        ->args([
            '$roleHierarchy' => service('security.role_hierarchy'),
            '$defaultMinutes' => abstract_arg('user.idle_timeout.default_minutes'),
            '$roles' => abstract_arg('user.idle_timeout.roles'),
            '$siteSetting' => service($id . 'idle_timeout_site_setting'),
        ]);
    $services->alias(IdleTimeout::class, $id . 'idle_timeout');

    $services->set($id . 'max_age', SessionMaxAge::class)
        ->args(['$days' => abstract_arg('user.session_max_age_days')]);

    $services->set($id . 'current_session_end', CurrentSessionEnd::class)
        ->args([
            '$tokenStorage' => service('security.token_storage'),
            '$storage' => service('cwa_api.refresh_token.storage'),
            '$maxAge' => service($id . 'max_age'),
        ])
        ->tag('kernel.reset', ['method' => 'reset']);

    $services->set($id . 'idle_session_guard', IdleSessionGuard::class)
        ->args([
            '$storage' => service('cwa_api.refresh_token.storage'),
            '$idleTimeout' => service($id . 'idle_timeout'),
            '$clock' => service('clock'),
            '$auditLog' => service('cwa_api.audit_log'),
            '$maxAge' => service($id . 'max_age'),
        ]);
    $services->alias(IdleSessionGuard::class, $id . 'idle_session_guard');

    $services->set($id . 'idle_timeout_roles_listener', IdleTimeoutRolesListener::class)
        ->args([service($id . 'idle_timeout')])
        ->autoconfigure(false)
        ->tag('doctrine.event_listener', ['event' => DoctrineEvents::onFlush]);

    $services->set($id . 'liveness_listener', SessionLivenessListener::class)
        ->args([
            '$storage' => service('cwa_api.refresh_token.storage'),
            '$requestStack' => service('request_stack'),
            '$idleSessionGuard' => service($id . 'idle_session_guard'),
            '$currentSessionEnd' => service($id . 'current_session_end'),
        ])
        ->tag('kernel.event_listener', ['event' => Events::JWT_AUTHENTICATED, 'method' => 'onJWTAuthenticated']);

    $services->set($id . 'sign_out_everywhere', SignOutEverywhere::class)
        ->args([
            '$storage' => service('cwa_api.refresh_token.storage'),
            '$twoFactorStore' => service('cwa_api.two_factor.store'),
            '$auditLog' => service('cwa_api.audit_log'),
            '$connections' => service('cwa_api.mcp.sign_in.connections')->nullOnInvalid(),
        ]);
    $services->alias(SignOutEverywhere::class, $id . 'sign_out_everywhere');

    $services->set(SignOutEverywhereAction::class)
        ->args([
            '$requests' => service('cwa_api.two_factor.requests'),
            '$authorizationChecker' => service('security.authorization_checker'),
            '$signOutEverywhere' => service($id . 'sign_out_everywhere'),
            '$cookieProvider' => service('cwa_api.jwt_cookie_provider'),
            '$mercureAuthorization' => service('cwa_api.mercure.authorization'),
            '$twoFactorCookies' => service('cwa_api.two_factor.cookies'),
            '$ssoProof' => service('cwa_api.sso.proof')->nullOnInvalid(),
        ])
        ->public()
        ->tag('controller.service_arguments');

    $services->set('cwa_api.privacy.export', PersonalDataExport::class)
        ->args([
            '$entityManager' => service('doctrine.orm.entity_manager'),
            '$iriConverter' => service('api_platform.iri_converter'),
            '$auditLogReader' => service('cwa_api.audit_log.reader'),
            '$roleHierarchy' => service('security.role_hierarchy'),
            '$idleTimeout' => service($id . 'idle_timeout'),
            '$refreshTokenClass' => abstract_arg('refresh_token.options.class'),
            '$changeHistory' => service('cwa_api.repository.change_history_entry')->nullOnInvalid(),
            '$changeHistoryContributors' => service('cwa_api.repository.change_history_contributor')->nullOnInvalid(),
            '$connections' => service('cwa_api.mcp.sign_in.connections')->nullOnInvalid(),
            '$allowedHosts' => service('cwa_api.mcp.sign_in.allowed_hosts')->nullOnInvalid(),
        ]);
    $services->alias(PersonalDataExport::class, 'cwa_api.privacy.export');

    $services->set(PersonalDataExportAction::class)
        ->args([
            service('cwa_api.two_factor.requests'),
            service('security.authorization_checker'),
            service('cwa_api.privacy.export'),
            service('cwa_api.audit_log'),
            service('cwa_api.privacy.step_up'),
        ])
        ->public()
        ->tag('controller.service_arguments');

    $services->set('cwa_api.privacy.step_up', PrivacyStepUp::class)
        ->args([service('cwa_api.two_factor.requests'), service('cwa_api.two_factor.step_up')]);

    $services->set('cwa_api.privacy.erasure', UserErasure::class)
        ->args([
            '$auditLogStore' => service('cwa_api.repository.audit_log_entry'),
            '$auditLog' => service('cwa_api.audit_log'),
            '$iriConverter' => service('api_platform.iri_converter'),
            '$userClass' => abstract_arg('user.class_name'),
            '$secret' => param('kernel.secret'),
            '$changeHistory' => service('cwa_api.repository.change_history_entry')->nullOnInvalid(),
            '$changeHistoryContributors' => service('cwa_api.repository.change_history_contributor')->nullOnInvalid(),
        ]);
    $services->alias(UserErasure::class, 'cwa_api.privacy.erasure');

    $services->set('cwa_api.privacy.deleter', UserDeleter::class)
        ->args([
            service('doctrine.orm.entity_manager'),
            service('cwa_api.helper.user.active_super_admins'),
            service($id . 'sign_out_everywhere'),
        ]);
    $services->alias(UserDeleter::class, 'cwa_api.privacy.deleter');

    $services->set('cwa_api.privacy.deletion_listener', UserDeletionListener::class)
        ->args([service('cwa_api.privacy.erasure'), service('cwa_api.audit_log')])
        ->tag('doctrine.event_listener', ['event' => DoctrineEvents::onFlush])
        ->tag('doctrine.event_listener', ['event' => DoctrineEvents::postFlush, 'priority' => -10])
        ->tag('kernel.reset', ['method' => 'reset']);

    $services->set(UserDeletionAction::class)
        ->args([
            '$requests' => service('cwa_api.two_factor.requests'),
            '$authorizationChecker' => service('security.authorization_checker'),
            '$stepUp' => service('cwa_api.privacy.step_up'),
            '$deleter' => service('cwa_api.privacy.deleter'),
            '$erasure' => service('cwa_api.privacy.erasure'),
            '$auditLog' => service('cwa_api.audit_log'),
            '$twoFactorCookies' => service('cwa_api.two_factor.cookies'),
            '$cookieProvider' => service('cwa_api.jwt_cookie_provider'),
            '$selfDeleteEnabled' => abstract_arg('user.self_delete.enabled'),
            '$mercureAuthorization' => service('cwa_api.mercure.authorization'),
            '$ssoProof' => service('cwa_api.sso.proof')->nullOnInvalid(),
        ])
        ->public()
        ->tag('controller.service_arguments');

    $services->set('cwa_api.command.user_forget', UserForgetCommand::class)
        ->args([
            '$users' => service(UserRepositoryInterface::class),
            '$entityManager' => service('doctrine.orm.entity_manager'),
            '$userClass' => abstract_arg('user.class_name'),
            '$deleter' => service('cwa_api.privacy.deleter'),
            '$erasure' => service('cwa_api.privacy.erasure'),
            '$auditLog' => service('cwa_api.audit_log'),
        ])
        ->tag('console.command', ['command' => UserForgetCommand::NAME]);

    $services->set('cwa_api.command.audit_log_pseudonym', AuditLogPseudonymCommand::class)
        ->args([service('cwa_api.privacy.erasure')])
        ->tag('console.command', ['command' => AuditLogPseudonymCommand::NAME]);

    $services->set('cwa_api.validator.allowed_idle_timeout', AllowedIdleTimeoutValidator::class)
        ->args([service('doctrine'), service('security.token_storage'), service($id . 'idle_timeout')])
        ->tag('validator.constraint_validator');
    $services->alias(AllowedIdleTimeoutValidator::class, 'cwa_api.validator.allowed_idle_timeout');
};
