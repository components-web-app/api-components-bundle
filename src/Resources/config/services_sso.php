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

use Cwa\ApiBundle\Action\Sso\CallbackAction;
use Cwa\ApiBundle\Action\Sso\IdentitiesAction;
use Cwa\ApiBundle\Action\Sso\ProvidersAction;
use Cwa\ApiBundle\Action\Sso\SsoRouteLoader;
use Cwa\ApiBundle\Action\Sso\StartAction;
use Cwa\ApiBundle\DataProvider\StateProvider\SsoProvidersStateProvider;
use Cwa\ApiBundle\EventListener\Sso\SsoOnlyListener;
use Cwa\ApiBundle\Helper\Sso\AuthorizationRequests;
use Cwa\ApiBundle\Helper\Sso\SsoAccounts;
use Cwa\ApiBundle\Helper\Sso\SsoProof;
use Cwa\ApiBundle\Helper\Sso\SsoProviders;
use Cwa\ApiBundle\Helper\Sso\SsoRateLimiter;
use Cwa\ApiBundle\Helper\Sso\SsoSessionStarter;
use Cwa\ApiBundle\Helper\Sso\SsoUrls;
use Cwa\ApiBundle\Helper\Sso\SsoUserProviders;
use Cwa\ApiBundle\Helper\Sso\StateCookie;
use Cwa\ApiBundle\Repository\Sso\SsoAuthorizationRequestRepository;
use Cwa\ApiBundle\Repository\Sso\SsoIdentityRepository;
use Cwa\ApiBundle\Repository\User\UserRepositoryInterface;
use Cwa\ApiBundle\Security\ClientAddressResolverInterface;
use Cwa\ApiBundle\Security\EventListener\PasswordLoginListener;
use Cwa\ApiBundle\Validator\Constraints\SsoOnlyRequiresIdentityValidator;
use Doctrine\ORM\Events;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Security\Http\Event\CheckPassportEvent;

return static function (ContainerConfigurator $configurator): void {
    $services = $configurator->services();
    $id = 'cwa_api.sso.';
    $logger = service('logger')->nullOnInvalid();

    $services->set($id . 'route_loader', SsoRouteLoader::class)->args([
        '$isEnabled' => abstract_arg('whether a provider is enabled'),
    ])->tag('routing.route_loader');
    $services->set($id . 'providers', SsoProviders::class)->args(['$providers' => []]);
    $services->alias(SsoProviders::class, $id . 'providers');
    $services->set($id . 'urls', SsoUrls::class)->args([
        '$urlGenerator' => service('router'),
        '$apiOrigin' => abstract_arg('sso.api_origin'),
        '$frontEndOrigin' => abstract_arg('sso.front_end_origin'),
        '$loginPath' => abstract_arg('sso.login_path'),
        '$defaultRedirectPath' => abstract_arg('sso.default_redirect_path'),
    ]);
    $services->set(SsoIdentityRepository::class)->args([service('doctrine')])->tag('doctrine.repository_service');
    $services->alias('cwa_api.repository.sso_identity', SsoIdentityRepository::class);
    $services->set(SsoAuthorizationRequestRepository::class)->args([service('doctrine')])->tag('doctrine.repository_service');
    $services->alias('cwa_api.repository.sso_authorization_request', SsoAuthorizationRequestRepository::class);
    $services->set($id . 'accounts', SsoAccounts::class)->args([
        service('doctrine'),
        service('cwa_api.repository.sso_identity'),
        service(UserRepositoryInterface::class),
        service('security.role_hierarchy'),
        service('clock'),
    ]);
    $services->alias(SsoAccounts::class, $id . 'accounts');
    $services->set($id . 'user_providers', SsoUserProviders::class)
        ->args([service('cwa_api.repository.sso_identity')])
        ->tag('kernel.reset', ['method' => 'reset']);
    $services->alias(SsoUserProviders::class, $id . 'user_providers');
    $services->set('cwa_api.api_platform.state_provider.sso_providers', SsoProvidersStateProvider::class)
        ->autoconfigure(false)
        ->decorate('api_platform.state_provider.read', null, -76)
        ->args([service('cwa_api.api_platform.state_provider.sso_providers.inner'), service($id . 'user_providers')]);
    $services->alias(SsoProvidersStateProvider::class, 'cwa_api.api_platform.state_provider.sso_providers');
    $services->set($id . 'authorization_requests', AuthorizationRequests::class)->args([service('cwa_api.repository.sso_authorization_request'), service('clock'), param('kernel.secret')]);
    $services->set($id . 'proof', SsoProof::class)->args([
        '$tokens' => service('cwa_api.two_factor.signed_tokens'),
        '$urlGenerator' => service('router'),
        '$jwtCookieProvider' => service('cwa_api.jwt_cookie_provider'),
        '$clock' => service('clock'),
        '$requests' => service('request_stack'),
    ]);
    $services->alias(SsoProof::class, $id . 'proof');
    $services->set($id . 'state_cookie', StateCookie::class)->args([
        '$urls' => service($id . 'urls'),
        '$jwtCookieProvider' => service('cwa_api.jwt_cookie_provider'),
        '$clock' => service('clock'),
    ]);
    $services->set($id . 'rate_limiter', SsoRateLimiter::class)->args([
        '$limiter' => service('cwa_api.security.attempt_limiter'),
        '$addresses' => service(ClientAddressResolverInterface::SERVICE_ID),
    ]);
    $services->set($id . 'session_starter', SsoSessionStarter::class)->args([
        service('lexik_jwt_authentication.handler.authentication_success'),
        service('security.token_storage'),
        service('cwa_api.security.user_checker'),
    ]);
    $services->set($id . 'sso_only_listener', SsoOnlyListener::class)
        ->args(['$refreshTokens' => service('cwa_api.refresh_token.storage'), '$passwordHasher' => service(UserPasswordHasherInterface::class)])
        ->tag('doctrine.event_listener', ['event' => Events::onFlush])
        ->tag('doctrine.event_listener', ['event' => Events::postUpdate]);
    $services->set($id . 'password_login_listener', PasswordLoginListener::class)
        ->tag('kernel.event_listener', ['event' => CheckPassportEvent::class, 'priority' => PasswordLoginListener::PRIORITY]);
    $services->set('cwa_api.validator.sso_only_requires_identity', SsoOnlyRequiresIdentityValidator::class)
        ->args([service('doctrine'), service($id . 'accounts')])
        ->tag('validator.constraint_validator');
    $services->alias(SsoOnlyRequiresIdentityValidator::class, 'cwa_api.validator.sso_only_requires_identity');

    $services->set(ProvidersAction::class)->args([service($id . 'providers'), service($id . 'urls')])->tag('controller.service_arguments');
    $services->set(StartAction::class)->args([
        service($id . 'providers'),
        service($id . 'authorization_requests'),
        service($id . 'state_cookie'),
        service($id . 'urls'),
        service($id . 'rate_limiter'),
        service('cwa_api.two_factor.requests'),
        service('cwa_api.two_factor.step_up'),
        service($id . 'accounts'),
    ])->tag('controller.service_arguments');
    $services->set(CallbackAction::class)->args([
        service($id . 'providers'),
        service($id . 'authorization_requests'),
        service($id . 'state_cookie'),
        service($id . 'urls'),
        service($id . 'rate_limiter'),
        service($id . 'accounts'),
        service($id . 'session_starter'),
        service('cwa_api.two_factor.requests'),
        service('doctrine.orm.entity_manager'),
        service('cwa_api.helper.user.mailer'),
        service($id . 'proof'),
        $logger,
        service('cwa_api.audit_log'),
    ])->tag('controller.service_arguments');
    $services->set(IdentitiesAction::class)->args([
        service('cwa_api.two_factor.requests'),
        service($id . 'accounts'),
        service('doctrine.orm.entity_manager'),
        service('cwa_api.helper.user.mailer'),
        service('cwa_api.two_factor.step_up'),
        service($id . 'providers'),
        $logger,
        service('cwa_api.audit_log'),
    ])->tag('controller.service_arguments');
};
