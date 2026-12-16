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

use Cwa\ApiBundle\Action\TwoFactor\ConfirmTotpAction;
use Cwa\ApiBundle\Action\TwoFactor\DeletePasskeyAction;
use Cwa\ApiBundle\Action\TwoFactor\DisableAction;
use Cwa\ApiBundle\Action\TwoFactor\PasskeyCreationOptionsAction;
use Cwa\ApiBundle\Action\TwoFactor\RecoveryCodesAction;
use Cwa\ApiBundle\Action\TwoFactor\RegisterPasskeyAction;
use Cwa\ApiBundle\Action\TwoFactor\ResetAction;
use Cwa\ApiBundle\Action\TwoFactor\SignInAction;
use Cwa\ApiBundle\Action\TwoFactor\SkipSetupAction;
use Cwa\ApiBundle\Action\TwoFactor\StartTotpAction;
use Cwa\ApiBundle\Action\TwoFactor\StatusAction;
use Cwa\ApiBundle\Command\UserResetTwoFactorCommand;
use Cwa\ApiBundle\DataProvider\StateProvider\TwoFactorMethodsStateProvider;
use Cwa\ApiBundle\EventListener\TwoFactor\PasswordChangeListener;
use Cwa\ApiBundle\EventListener\TwoFactor\SessionCookieGuardListener;
use Cwa\ApiBundle\EventListener\TwoFactor\TwoFactorSessionListener;
use Cwa\ApiBundle\Helper\TwoFactor\AccountChangeFactor;
use Cwa\ApiBundle\Helper\TwoFactor\FailedCodeLimiter;
use Cwa\ApiBundle\Helper\TwoFactor\Passkeys;
use Cwa\ApiBundle\Helper\TwoFactor\SecondFactor;
use Cwa\ApiBundle\Helper\TwoFactor\SecretBox;
use Cwa\ApiBundle\Helper\TwoFactor\SessionIssuer;
use Cwa\ApiBundle\Helper\TwoFactor\SignedTokens;
use Cwa\ApiBundle\Helper\TwoFactor\StepUp;
use Cwa\ApiBundle\Helper\TwoFactor\TotpAuthenticator;
use Cwa\ApiBundle\Helper\TwoFactor\TwoFactorCookies;
use Cwa\ApiBundle\Helper\TwoFactor\TwoFactorEnrolment;
use Cwa\ApiBundle\Helper\TwoFactor\TwoFactorMethods;
use Cwa\ApiBundle\Helper\TwoFactor\TwoFactorPolicy;
use Cwa\ApiBundle\Helper\TwoFactor\TwoFactorProof;
use Cwa\ApiBundle\Helper\TwoFactor\TwoFactorReset;
use Cwa\ApiBundle\Helper\TwoFactor\TwoFactorSessionResponder;
use Cwa\ApiBundle\Helper\TwoFactor\TwoFactorSetupSkip;
use Cwa\ApiBundle\Helper\TwoFactor\TwoFactorStore;
use Cwa\ApiBundle\Repository\TwoFactor\TwoFactorPasskeyRepository;
use Cwa\ApiBundle\Repository\TwoFactor\TwoFactorRecoveryCodeRepository;
use Cwa\ApiBundle\Repository\User\UserRepositoryInterface;
use Cwa\ApiBundle\Security\ClientAddressResolverInterface;
use Cwa\ApiBundle\Security\Http\AccountRequests;
use Cwa\ApiBundle\Security\Http\AttemptLimitExceptionListener;
use Cwa\ApiBundle\Security\Http\CrossSiteRequestListener;
use Cwa\ApiBundle\Security\PasswordAttemptLimiter;
use Cwa\ApiBundle\Security\TwoFactorAuthenticationSuccessHandler;
use Doctrine\ORM\Events;
use Symfony\Component\HttpKernel\KernelEvents;

return static function (ContainerConfigurator $configurator): void {
    $services = $configurator->services();
    $id = 'cwa_api.two_factor.';
    $logger = service('logger')->nullOnInvalid();
    $alias = static function (string $class, string $serviceId) use ($services): void {
        $services->alias($class, $serviceId);
    };

    $services->set($id . 'proof', TwoFactorProof::class)->tag('kernel.reset', ['method' => 'reset']);
    $alias(TwoFactorProof::class, $id . 'proof');
    $services->set($id . 'secret_box', SecretBox::class)->args([param('kernel.secret')]);
    $services->set($id . 'signed_tokens', SignedTokens::class)->args([param('kernel.secret'), service('clock')]);
    $alias(SignedTokens::class, $id . 'signed_tokens');
    $services->set($id . 'totp', TotpAuthenticator::class)->args([service('clock')]);
    $services->set(TwoFactorRecoveryCodeRepository::class)->args([service('doctrine')])->tag('doctrine.repository_service');
    $alias('cwa_api.repository.two_factor_recovery_code', TwoFactorRecoveryCodeRepository::class);
    $services->set(TwoFactorPasskeyRepository::class)->args([service('doctrine')])->tag('doctrine.repository_service');
    $alias('cwa_api.repository.two_factor_passkey', TwoFactorPasskeyRepository::class);
    $services->set($id . 'store', TwoFactorStore::class)->args([service('doctrine.orm.entity_manager'), service('cwa_api.repository.two_factor_recovery_code'), service('cwa_api.repository.two_factor_passkey'), service($id . 'secret_box'), service('clock'), param('kernel.secret')]);
    $alias(TwoFactorStore::class, $id . 'store');
    $services->set($id . 'setup_skip', TwoFactorSetupSkip::class)
        ->args([
            '$registry' => service('doctrine'),
            '$clock' => service('clock'),
            '$configuredDays' => abstract_arg('two_factor.setup_skip_days'),
            '$deadlineEnforced' => abstract_arg('two_factor.enforce_setup_deadline'),
        ])
        ->tag('kernel.reset', ['method' => 'reset']);
    $alias(TwoFactorSetupSkip::class, $id . 'setup_skip');
    $services->set($id . 'policy', TwoFactorPolicy::class)->args([
        '$roleHierarchy' => service('security.role_hierarchy'),
        '$requiredRoles' => abstract_arg('two_factor.required_roles'),
        '$trustedDeviceEnabled' => abstract_arg('two_factor.trusted_device.enabled'),
        '$trustedDeviceDays' => abstract_arg('two_factor.trusted_device.lifetime_days'),
        '$trustedDeviceForRequiredRoles' => abstract_arg('two_factor.trusted_device.required_roles'),
        '$enforceRequiredRoles' => abstract_arg('two_factor.enforce_required_roles'),
        '$setupSkip' => service($id . 'setup_skip'),
    ]);
    $alias(TwoFactorPolicy::class, $id . 'policy');
    $services->set($id . 'passkeys', Passkeys::class)->args([
        '$rpId' => abstract_arg('two_factor.passkeys.rp_id'),
        '$rpName' => abstract_arg('website_name'),
        '$allowedOrigins' => abstract_arg('two_factor.passkeys.allowed_origins'),
        '$tokens' => service($id . 'signed_tokens'),
        '$store' => service($id . 'store'),
        '$clock' => service('clock'),
        '$defaultOrigin' => abstract_arg('user.email_links.default_origin'),
    ]);
    $services->set($id . 'code_limiter', FailedCodeLimiter::class)->args([
        '$limiter' => service('cwa_api.security.attempt_limiter'),
        '$addresses' => service(ClientAddressResolverInterface::SERVICE_ID),
        '$attempts' => service('cwa_api.repository.attempt_count'),
    ]);
    $services->set($id . 'second_factor', SecondFactor::class)->args([
        service($id . 'store'),
        service($id . 'totp'),
        service($id . 'passkeys'),
        service($id . 'code_limiter'),
        $logger,
        service('cwa_api.helper.user.mailer'),
        service('cwa_api.audit_log'),
    ]);
    $alias(SecondFactor::class, $id . 'second_factor');
    $services->set($id . 'methods', TwoFactorMethods::class)
        ->args([service('cwa_api.repository.two_factor_passkey'), service('cwa_api.repository.two_factor_recovery_code'), service($id . 'store'), service($id . 'passkeys')])
        ->tag('kernel.reset', ['method' => 'reset']);
    $alias(TwoFactorMethods::class, $id . 'methods');
    $services->set('cwa_api.api_platform.state_provider.two_factor_methods', TwoFactorMethodsStateProvider::class)
        ->autoconfigure(false)
        ->decorate('api_platform.state_provider.read', null, -75)
        ->args([service('cwa_api.api_platform.state_provider.two_factor_methods.inner'), service($id . 'methods')]);
    $alias(TwoFactorMethodsStateProvider::class, 'cwa_api.api_platform.state_provider.two_factor_methods');
    $services->set($id . 'password_limiter', PasswordAttemptLimiter::class)->args([
        '$limiter' => service('cwa_api.security.attempt_limiter'),
        '$keyPrefix' => AccountRequests::PASSWORD_KEY_PREFIX,
    ]);
    $services->set($id . 'requests', AccountRequests::class)->args([
        '$tokenStorage' => service('security.token_storage'),
        '$entityManager' => service('doctrine.orm.entity_manager'),
        '$passwordHasher' => service('security.user_password_hasher'),
        '$passwordLimiter' => service($id . 'password_limiter'),
        '$userClass' => abstract_arg('user.class_name'),
        '$ssoProof' => service('cwa_api.sso.proof'),
    ]);
    $services->set($id . 'cookies', TwoFactorCookies::class)->args([
        '$tokens' => service($id . 'signed_tokens'),
        '$urlGenerator' => service('router'),
        '$jwtCookieProvider' => service('cwa_api.jwt_cookie_provider'),
        '$clock' => service('clock'),
    ]);
    $alias(TwoFactorCookies::class, $id . 'cookies');
    $services->set($id . 'session_issuer', SessionIssuer::class)->args([
        '$handler' => service($id . 'authentication_success_handler.inner'),
        '$proof' => service($id . 'proof'),
        '$refreshTokens' => service('cwa_api.refresh_token.storage'),
        '$tokenStorage' => service('security.token_storage'),
    ]);
    $services->set($id . 'authentication_success_handler', TwoFactorAuthenticationSuccessHandler::class)
        ->decorate('lexik_jwt_authentication.handler.authentication_success')
        ->args([
            service('.inner'),
            service($id . 'policy'),
            service($id . 'second_factor'),
            service($id . 'cookies'),
            service($id . 'session_issuer'),
        ]);
    $services->set($id . 'step_up', StepUp::class)
        ->args([service($id . 'second_factor'), service($id . 'requests'), service('request_stack')]);
    $alias(StepUp::class, $id . 'step_up');
    $services->set($id . 'account_change_factor', AccountChangeFactor::class)
        ->args(['$registry' => service('doctrine'), '$stepUp' => service($id . 'step_up')]);
    $alias(AccountChangeFactor::class, $id . 'account_change_factor');
    $services->set($id . 'reset', TwoFactorReset::class)->args([
        service($id . 'store'),
        service($id . 'session_issuer'),
        service('cwa_api.helper.user.mailer'),
        service($id . 'code_limiter'),
        $logger,
    ]);
    $services->set($id . 'limit_exception_listener', AttemptLimitExceptionListener::class)
        ->tag('kernel.event_listener', ['event' => KernelEvents::EXCEPTION, 'method' => 'onKernelException', 'priority' => 10]);
    $services->set($id . 'session_cookie_guard', SessionCookieGuardListener::class)
        ->args(['$cookieProvider' => service('cwa_api.jwt_cookie_provider'), '$requests' => service($id . 'requests')])
        ->tag('kernel.event_listener', ['event' => KernelEvents::RESPONSE, 'method' => 'onKernelResponse', 'priority' => -20]);
    $services->set($id . 'cross_site_listener', CrossSiteRequestListener::class)
        ->tag('kernel.event_listener', ['event' => KernelEvents::REQUEST, 'method' => 'onKernelRequest', 'priority' => 30]);
    $services->set($id . 'session_listener', TwoFactorSessionListener::class)
        ->args([service('security.token_storage'), service($id . 'policy'), service($id . 'requests')])
        ->tag('kernel.event_listener', ['event' => KernelEvents::REQUEST, 'method' => 'onKernelRequest', 'priority' => 7]);
    $services->set($id . 'password_change_listener', PasswordChangeListener::class)
        ->tag('doctrine.event_listener', ['event' => Events::onFlush, 'priority' => 200]);
    $services->set(SignInAction::class)->args([
        service($id . 'cookies'),
        service($id . 'requests'),
        service($id . 'second_factor'),
        service($id . 'passkeys'),
        service($id . 'session_issuer'),
        service($id . 'policy'),
    ])->tag('controller.service_arguments');
    $services->set($id . 'enrolment', TwoFactorEnrolment::class)->args([
        '$requests' => service($id . 'requests'),
        '$cookies' => service($id . 'cookies'),
        '$secondFactor' => service($id . 'second_factor'),
    ]);
    $services->set($id . 'session_responder', TwoFactorSessionResponder::class)->args([
        '$cookies' => service($id . 'cookies'),
        '$store' => service($id . 'store'),
        '$sessions' => service($id . 'session_issuer'),
        '$logger' => $logger,
    ]);
    $services->set(StatusAction::class)->args([
        '$enrolment' => service($id . 'enrolment'),
        '$store' => service($id . 'store'),
        '$secondFactor' => service($id . 'second_factor'),
        '$passkeys' => service($id . 'passkeys'),
        '$policy' => service($id . 'policy'),
    ])->tag('controller.service_arguments');
    $services->set(SkipSetupAction::class)->args([
        '$enrolment' => service($id . 'enrolment'),
        '$sessions' => service($id . 'session_responder'),
        '$cookies' => service($id . 'cookies'),
        '$store' => service($id . 'store'),
        '$policy' => service($id . 'policy'),
        '$logger' => $logger,
        '$auditLog' => service('cwa_api.audit_log'),
    ])->tag('controller.service_arguments');
    $services->set(StartTotpAction::class)->args([
        '$enrolment' => service($id . 'enrolment'),
        '$store' => service($id . 'store'),
        '$issuer' => abstract_arg('the website name'),
    ])->tag('controller.service_arguments');
    $services->set(ConfirmTotpAction::class)->args([
        '$enrolment' => service($id . 'enrolment'),
        '$requests' => service($id . 'requests'),
        '$sessions' => service($id . 'session_responder'),
        '$store' => service($id . 'store'),
        '$secondFactor' => service($id . 'second_factor'),
        '$logger' => $logger,
    ])->tag('controller.service_arguments');
    $services->set(DisableAction::class)->args([
        '$enrolment' => service($id . 'enrolment'),
        '$requests' => service($id . 'requests'),
        '$responder' => service($id . 'session_responder'),
        '$sessions' => service($id . 'session_issuer'),
        '$store' => service($id . 'store'),
        '$policy' => service($id . 'policy'),
        '$logger' => $logger,
    ])->tag('controller.service_arguments');
    $services->set(RecoveryCodesAction::class)->args([
        '$enrolment' => service($id . 'enrolment'),
        '$requests' => service($id . 'requests'),
        '$store' => service($id . 'store'),
    ])->tag('controller.service_arguments');
    $services->set(PasskeyCreationOptionsAction::class)->args([
        '$enrolment' => service($id . 'enrolment'),
        '$passkeys' => service($id . 'passkeys'),
    ])->tag('controller.service_arguments');
    $services->set(RegisterPasskeyAction::class)->args([
        '$enrolment' => service($id . 'enrolment'),
        '$requests' => service($id . 'requests'),
        '$sessions' => service($id . 'session_responder'),
        '$store' => service($id . 'store'),
        '$passkeys' => service($id . 'passkeys'),
        '$logger' => $logger,
    ])->tag('controller.service_arguments');
    $services->set(DeletePasskeyAction::class)->args([
        '$enrolment' => service($id . 'enrolment'),
        '$requests' => service($id . 'requests'),
        '$store' => service($id . 'store'),
        '$logger' => $logger,
    ])->tag('controller.service_arguments');
    $services->set(ResetAction::class)->args([
        service($id . 'requests'),
        service('security.authorization_checker'),
        service($id . 'reset'),
        service($id . 'step_up'),
    ])->tag('controller.service_arguments');

    $services->set($id . 'command.reset', UserResetTwoFactorCommand::class)
        ->args([service(UserRepositoryInterface::class), service($id . 'reset')])
        ->tag('console.command');
};
