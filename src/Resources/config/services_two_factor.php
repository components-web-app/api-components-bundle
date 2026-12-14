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

use Doctrine\ORM\Events;
use Silverback\ApiComponentsBundle\Command\UserResetTwoFactorCommand;
use Silverback\ApiComponentsBundle\DataProvider\StateProvider\TwoFactorMethodsStateProvider;
use Silverback\ApiComponentsBundle\Repository\User\UserRepositoryInterface;
use Silverback\ApiComponentsBundle\Security\ClientAddressResolverInterface;
use Silverback\ApiComponentsBundle\Security\EventListener\AttemptLimitExceptionListener;
use Silverback\ApiComponentsBundle\Security\PasswordAttemptLimiter;
use Silverback\ApiComponentsBundle\TwoFactor\Action\ManageAction;
use Silverback\ApiComponentsBundle\TwoFactor\Action\ResetAction;
use Silverback\ApiComponentsBundle\TwoFactor\Action\SignInAction;
use Silverback\ApiComponentsBundle\TwoFactor\EventListener\CrossSiteRequestListener;
use Silverback\ApiComponentsBundle\TwoFactor\EventListener\PasswordChangeListener;
use Silverback\ApiComponentsBundle\TwoFactor\EventListener\SessionCookieGuardListener;
use Silverback\ApiComponentsBundle\TwoFactor\EventListener\TwoFactorSessionListener;
use Silverback\ApiComponentsBundle\TwoFactor\EventListener\UserAssociationListener;
use Silverback\ApiComponentsBundle\TwoFactor\FailedCodeLimiter;
use Silverback\ApiComponentsBundle\TwoFactor\Passkeys;
use Silverback\ApiComponentsBundle\TwoFactor\SecondFactor;
use Silverback\ApiComponentsBundle\TwoFactor\SecretBox;
use Silverback\ApiComponentsBundle\TwoFactor\SessionIssuer;
use Silverback\ApiComponentsBundle\TwoFactor\SignedTokens;
use Silverback\ApiComponentsBundle\TwoFactor\StepUp;
use Silverback\ApiComponentsBundle\TwoFactor\TotpAuthenticator;
use Silverback\ApiComponentsBundle\TwoFactor\TwoFactorAuthenticationSuccessHandler;
use Silverback\ApiComponentsBundle\TwoFactor\TwoFactorCookies;
use Silverback\ApiComponentsBundle\TwoFactor\TwoFactorMethods;
use Silverback\ApiComponentsBundle\TwoFactor\TwoFactorPolicy;
use Silverback\ApiComponentsBundle\TwoFactor\TwoFactorProof;
use Silverback\ApiComponentsBundle\TwoFactor\TwoFactorRequests;
use Silverback\ApiComponentsBundle\TwoFactor\TwoFactorReset;
use Silverback\ApiComponentsBundle\TwoFactor\TwoFactorSetupSkip;
use Silverback\ApiComponentsBundle\TwoFactor\TwoFactorStore;
use Symfony\Component\HttpKernel\KernelEvents;

return static function (ContainerConfigurator $configurator): void {
    $services = $configurator->services();
    $id = 'silverback.api_components.two_factor.';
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
    $services->set($id . 'store', TwoFactorStore::class)->args([service('doctrine.orm.entity_manager'), service($id . 'secret_box'), service('clock'), param('kernel.secret'), false]);
    $alias(TwoFactorStore::class, $id . 'store');
    $services->set($id . 'setup_skip', TwoFactorSetupSkip::class)
        ->args([service('doctrine'), service('clock'), TwoFactorSetupSkip::DEFAULT_DAYS, false])
        ->tag('kernel.reset', ['method' => 'reset']);
    $alias(TwoFactorSetupSkip::class, $id . 'setup_skip');
    $services->set($id . 'policy', TwoFactorPolicy::class)->args([service('security.role_hierarchy'), [], true, 30, false, true, service($id . 'setup_skip')]);
    $alias(TwoFactorPolicy::class, $id . 'policy');
    $services->set($id . 'passkeys', Passkeys::class)->args([null, '', [], service($id . 'signed_tokens'), service($id . 'store'), service('clock'), null]);
    $services->set($id . 'code_limiter', FailedCodeLimiter::class)->args([
        service('silverback.api_components.security.attempt_counter'),
        service(ClientAddressResolverInterface::SERVICE_ID),
        service('clock'),
        service('doctrine'),
    ]);
    $services->set($id . 'second_factor', SecondFactor::class)->args([
        service($id . 'store'),
        service($id . 'totp'),
        service($id . 'passkeys'),
        service($id . 'code_limiter'),
        $logger,
        service('silverback.api_components.helper.user.mailer'),
        service('silverback.api_components.audit_log'),
    ]);
    $alias(SecondFactor::class, $id . 'second_factor');
    $services->set($id . 'methods', TwoFactorMethods::class)
        ->args([service('doctrine.orm.entity_manager'), service($id . 'store'), service($id . 'passkeys')])
        ->tag('kernel.reset', ['method' => 'reset']);
    $alias(TwoFactorMethods::class, $id . 'methods');
    $services->set('silverback.api_components.api_platform.state_provider.two_factor_methods', TwoFactorMethodsStateProvider::class)
        ->autoconfigure(false)
        ->decorate('api_platform.state_provider.read', null, -75)
        ->args([service('silverback.api_components.api_platform.state_provider.two_factor_methods.inner'), service($id . 'methods')]);
    $alias(TwoFactorMethodsStateProvider::class, 'silverback.api_components.api_platform.state_provider.two_factor_methods');
    $services->set($id . 'password_limiter', PasswordAttemptLimiter::class)->args([
        service('silverback.api_components.security.attempt_counter'),
        TwoFactorRequests::PASSWORD_KEY_PREFIX,
    ]);
    $services->set($id . 'requests', TwoFactorRequests::class)->args([
        service('security.token_storage'),
        service('doctrine.orm.entity_manager'),
        service('security.user_password_hasher'),
        service($id . 'password_limiter'),
        '',
        service('silverback.api_components.sso.proof'),
    ]);
    $services->set($id . 'cookies', TwoFactorCookies::class)->args([
        service($id . 'signed_tokens'),
        service('router'),
        service('lexik_jwt_authentication.cookie_provider.api_component'),
        service('clock'),
    ]);
    $alias(TwoFactorCookies::class, $id . 'cookies');
    $services->set($id . 'session_issuer', SessionIssuer::class)->args([
        service($id . 'authentication_success_handler.inner'),
        service($id . 'proof'),
        service('silverback.api_components.refresh_token.storage.doctrine'),
        service('security.token_storage'),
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
        ->args([service($id . 'second_factor'), service($id . 'requests'), service('request_stack')])
        ->tag('kernel.reset', ['method' => 'reset']);
    $alias(StepUp::class, $id . 'step_up');
    $services->set($id . 'reset', TwoFactorReset::class)->args([
        service($id . 'store'),
        service($id . 'session_issuer'),
        service('silverback.api_components.helper.user.mailer'),
        service($id . 'code_limiter'),
        $logger,
    ]);
    $services->set($id . 'limit_exception_listener', AttemptLimitExceptionListener::class)
        ->tag('kernel.event_listener', ['event' => KernelEvents::EXCEPTION, 'method' => 'onKernelException', 'priority' => 10]);
    $services->set($id . 'session_cookie_guard', SessionCookieGuardListener::class)
        ->args([service('lexik_jwt_authentication.cookie_provider.api_component'), service($id . 'requests')])
        ->tag('kernel.event_listener', ['event' => KernelEvents::RESPONSE, 'method' => 'onKernelResponse', 'priority' => -20]);
    $services->set($id . 'cross_site_listener', CrossSiteRequestListener::class)
        ->tag('kernel.event_listener', ['event' => KernelEvents::REQUEST, 'method' => 'onKernelRequest', 'priority' => 30]);
    $services->set($id . 'session_listener', TwoFactorSessionListener::class)
        ->args([service('security.token_storage'), service($id . 'policy'), service($id . 'requests')])
        ->tag('kernel.event_listener', ['event' => KernelEvents::REQUEST, 'method' => 'onKernelRequest', 'priority' => 7]);
    $services->set($id . 'password_change_listener', PasswordChangeListener::class)
        ->tag('doctrine.event_listener', ['event' => Events::onFlush, 'priority' => 200]);
    $services->set($id . 'user_association_listener', UserAssociationListener::class)
        ->args([''])
        ->tag('doctrine.event_listener', ['event' => Events::loadClassMetadata]);

    $services->set(SignInAction::class)->args([
        service($id . 'cookies'),
        service($id . 'requests'),
        service($id . 'second_factor'),
        service($id . 'passkeys'),
        service($id . 'session_issuer'),
        service($id . 'policy'),
    ])->tag('controller.service_arguments');
    $services->set(ManageAction::class)->args([
        service($id . 'requests'),
        service($id . 'cookies'),
        service($id . 'store'),
        service($id . 'second_factor'),
        service($id . 'passkeys'),
        service($id . 'session_issuer'),
        service($id . 'policy'),
        '',
        $logger,
        service('silverback.api_components.audit_log'),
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
