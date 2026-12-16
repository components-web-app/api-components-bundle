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
use Silverback\ApiComponentsBundle\Action\Sso\CallbackAction;
use Silverback\ApiComponentsBundle\Action\Sso\IdentitiesAction;
use Silverback\ApiComponentsBundle\Action\Sso\ProvidersAction;
use Silverback\ApiComponentsBundle\Action\Sso\SsoRouteLoader;
use Silverback\ApiComponentsBundle\Action\Sso\StartAction;
use Silverback\ApiComponentsBundle\DataProvider\StateProvider\SsoProvidersStateProvider;
use Silverback\ApiComponentsBundle\EventListener\Sso\SsoOnlyListener;
use Silverback\ApiComponentsBundle\Helper\Sso\AuthorizationRequests;
use Silverback\ApiComponentsBundle\Helper\Sso\SsoAccounts;
use Silverback\ApiComponentsBundle\Helper\Sso\SsoProof;
use Silverback\ApiComponentsBundle\Helper\Sso\SsoProviders;
use Silverback\ApiComponentsBundle\Helper\Sso\SsoRateLimiter;
use Silverback\ApiComponentsBundle\Helper\Sso\SsoSessionStarter;
use Silverback\ApiComponentsBundle\Helper\Sso\SsoUrls;
use Silverback\ApiComponentsBundle\Helper\Sso\SsoUserProviders;
use Silverback\ApiComponentsBundle\Helper\Sso\StateCookie;
use Silverback\ApiComponentsBundle\Repository\Sso\SsoAuthorizationRequestRepository;
use Silverback\ApiComponentsBundle\Repository\Sso\SsoIdentityRepository;
use Silverback\ApiComponentsBundle\Repository\User\UserRepositoryInterface;
use Silverback\ApiComponentsBundle\Security\ClientAddressResolverInterface;
use Silverback\ApiComponentsBundle\Security\EventListener\PasswordLoginListener;
use Silverback\ApiComponentsBundle\Validator\Constraints\SsoOnlyRequiresIdentityValidator;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Security\Http\Event\CheckPassportEvent;

return static function (ContainerConfigurator $configurator): void {
    $services = $configurator->services();
    $id = 'silverback.api_components.sso.';
    $logger = service('logger')->nullOnInvalid();

    $services->set($id . 'route_loader', SsoRouteLoader::class)->args([false])->tag('routing.route_loader');
    $services->set($id . 'providers', SsoProviders::class)->args([[]]);
    $services->alias(SsoProviders::class, $id . 'providers');
    $services->set($id . 'urls', SsoUrls::class)->args([service('router'), null, null, '/login', '/']);
    $services->set(SsoIdentityRepository::class)->args([service('doctrine')])->tag('doctrine.repository_service');
    $services->alias('silverback.api_components.repository.sso_identity', SsoIdentityRepository::class);
    $services->set(SsoAuthorizationRequestRepository::class)->args([service('doctrine')])->tag('doctrine.repository_service');
    $services->alias('silverback.api_components.repository.sso_authorization_request', SsoAuthorizationRequestRepository::class);
    $services->set($id . 'accounts', SsoAccounts::class)->args([
        service('doctrine'),
        service('silverback.api_components.repository.sso_identity'),
        service(UserRepositoryInterface::class),
        service('security.role_hierarchy'),
        service('clock'),
    ]);
    $services->alias(SsoAccounts::class, $id . 'accounts');
    $services->set($id . 'user_providers', SsoUserProviders::class)
        ->args([service('silverback.api_components.repository.sso_identity')])
        ->tag('kernel.reset', ['method' => 'reset']);
    $services->alias(SsoUserProviders::class, $id . 'user_providers');
    $services->set('silverback.api_components.api_platform.state_provider.sso_providers', SsoProvidersStateProvider::class)
        ->autoconfigure(false)
        ->decorate('api_platform.state_provider.read', null, -76)
        ->args([service('silverback.api_components.api_platform.state_provider.sso_providers.inner'), service($id . 'user_providers')]);
    $services->alias(SsoProvidersStateProvider::class, 'silverback.api_components.api_platform.state_provider.sso_providers');
    $services->set($id . 'authorization_requests', AuthorizationRequests::class)->args([service('silverback.api_components.repository.sso_authorization_request'), service('clock'), param('kernel.secret')]);
    $services->set($id . 'proof', SsoProof::class)->args([
        service('silverback.api_components.two_factor.signed_tokens'),
        service('router'),
        service('lexik_jwt_authentication.cookie_provider.api_component'),
        service('clock'),
        service('request_stack'),
    ]);
    $services->alias(SsoProof::class, $id . 'proof');
    $services->set($id . 'state_cookie', StateCookie::class)->args([
        service($id . 'urls'),
        service('lexik_jwt_authentication.cookie_provider.api_component'),
        service('clock'),
    ]);
    $services->set($id . 'rate_limiter', SsoRateLimiter::class)->args([
        '$limiter' => service('silverback.api_components.security.attempt_limiter'),
        '$addresses' => service(ClientAddressResolverInterface::SERVICE_ID),
    ]);
    $services->set($id . 'session_starter', SsoSessionStarter::class)->args([
        service('lexik_jwt_authentication.handler.authentication_success'),
        service('security.token_storage'),
        service('silverback.api_components.security.user_checker'),
    ]);
    $services->set($id . 'sso_only_listener', SsoOnlyListener::class)
        ->args([service('silverback.api_components.refresh_token.storage.doctrine'), service(UserPasswordHasherInterface::class)])
        ->tag('doctrine.event_listener', ['event' => Events::onFlush])
        ->tag('doctrine.event_listener', ['event' => Events::postUpdate]);
    $services->set($id . 'password_login_listener', PasswordLoginListener::class)
        ->tag('kernel.event_listener', ['event' => CheckPassportEvent::class, 'priority' => PasswordLoginListener::PRIORITY]);
    $services->set('silverback.api_components.validator.sso_only_requires_identity', SsoOnlyRequiresIdentityValidator::class)
        ->args([service('doctrine'), service($id . 'accounts')])
        ->tag('validator.constraint_validator');
    $services->alias(SsoOnlyRequiresIdentityValidator::class, 'silverback.api_components.validator.sso_only_requires_identity');

    $services->set(ProvidersAction::class)->args([service($id . 'providers'), service($id . 'urls')])->tag('controller.service_arguments');
    $services->set(StartAction::class)->args([
        service($id . 'providers'),
        service($id . 'authorization_requests'),
        service($id . 'state_cookie'),
        service($id . 'urls'),
        service($id . 'rate_limiter'),
        service('silverback.api_components.two_factor.requests'),
        service('silverback.api_components.two_factor.step_up'),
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
        service('silverback.api_components.two_factor.requests'),
        service('doctrine.orm.entity_manager'),
        service('silverback.api_components.helper.user.mailer'),
        service($id . 'proof'),
        $logger,
        service('silverback.api_components.audit_log'),
    ])->tag('controller.service_arguments');
    $services->set(IdentitiesAction::class)->args([
        service('silverback.api_components.two_factor.requests'),
        service($id . 'accounts'),
        service('doctrine.orm.entity_manager'),
        service('silverback.api_components.helper.user.mailer'),
        service('silverback.api_components.two_factor.step_up'),
        service($id . 'providers'),
        $logger,
        service('silverback.api_components.audit_log'),
    ])->tag('controller.service_arguments');
};
