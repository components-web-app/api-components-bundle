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
use Silverback\ApiComponentsBundle\Command\PurgeAssistantConnectionsCommand;
use Silverback\ApiComponentsBundle\Helper\Publishable\PublishableStatusChecker;
use Silverback\ApiComponentsBundle\Mcp\LiveChanges;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Action\AuthorizationRequestAction;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Action\AuthorizeAction;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Action\ConnectionsAction;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Action\DiscoveryAction;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Action\SignedInAdmin;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Action\TokenAction;
use Silverback\ApiComponentsBundle\Mcp\SignIn\AllowedHosts;
use Silverback\ApiComponentsBundle\Mcp\SignIn\AuthorizationRequests;
use Silverback\ApiComponentsBundle\Mcp\SignIn\ClientAddressResolverInterface;
use Silverback\ApiComponentsBundle\Mcp\SignIn\ClientIpAddressResolver;
use Silverback\ApiComponentsBundle\Mcp\SignIn\ClientMetadataFetcher;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Connections;
use Silverback\ApiComponentsBundle\Mcp\SignIn\CsrfTokens;
use Silverback\ApiComponentsBundle\Mcp\SignIn\EventListener\AccountChangeListener;
use Silverback\ApiComponentsBundle\Mcp\SignIn\EventListener\SignInRequestListener;
use Silverback\ApiComponentsBundle\Mcp\SignIn\EventListener\UserAssociationListener;
use Silverback\ApiComponentsBundle\Mcp\SignIn\LiveChangesGrant;
use Silverback\ApiComponentsBundle\Mcp\SignIn\OAuth\AssistantOAuthServer;
use Silverback\ApiComponentsBundle\Mcp\SignIn\OAuth\OAuthStorage;
use Silverback\ApiComponentsBundle\Mcp\SignIn\PasswordAttemptLimiter;
use Silverback\ApiComponentsBundle\Mcp\SignIn\RequestLimiter;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Security\AssistantAuthenticator;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Security\SignInChallenge;
use Silverback\ApiComponentsBundle\Mcp\SignIn\SignInUrls;
use Silverback\ApiComponentsBundle\Security\AttemptCounter;
use Silverback\ApiComponentsBundle\Security\UserChecker;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\CacheStorage;

return static function (ContainerConfigurator $configurator) {
    $services = $configurator->services()->defaults()->autoconfigure(false);
    $id = 'silverback.api_components.mcp.sign_in.';

    $services->set($id . 'urls', SignInUrls::class)->args([service('router'), '$apiOrigin' => null, '$frontEndOrigin' => null, '$connectPath' => null]);
    $services->set($id . 'allowed_hosts', AllowedHosts::class)->args([service('doctrine.orm.entity_manager'), '$builtIn' => []]);
    $services->set($id . 'requests', AuthorizationRequests::class)->args([service('doctrine.orm.entity_manager'), service('clock')]);
    $services->set($id . 'connections', Connections::class)->args([
        service('doctrine.orm.entity_manager'),
        service('clock'),
        service($id . 'allowed_hosts'),
        service(UserChecker::class),
        service('security.role_hierarchy'),
        service($id . 'urls'),
    ]);
    $services->set($id . 'csrf_tokens', CsrfTokens::class)->args([param('kernel.secret')]);

    $services->set($id . 'http_client', NoPrivateNetworkHttpClient::class)->args([service('http_client')])->tag('kernel.reset', ['method' => 'reset']);
    $services->set($id . 'metadata_fetcher', ClientMetadataFetcher::class)->args([service($id . 'http_client')]);

    $services->set(ClientIpAddressResolver::SERVICE_ID, ClientIpAddressResolver::class);
    $services->alias(ClientIpAddressResolver::class, ClientIpAddressResolver::SERVICE_ID);
    $services->set($id . 'rate_limiter_storage', CacheStorage::class)->args([service(RequestLimiter::POOL)]);
    foreach (['authorize' => RequestLimiter::AUTHORIZE, 'token' => RequestLimiter::TOKEN] as $name => $limit) {
        $services->set($id . $name . '_limiter', RequestLimiter::class)->args([
            inline_service(RateLimiterFactory::class)->args([$limit, service($id . 'rate_limiter_storage')]),
            service(ClientAddressResolverInterface::SERVICE_ID),
        ]);
    }

    $services->set($id . 'oauth_storage', OAuthStorage::class)->args([service($id . 'connections')]);
    $services->set($id . 'oauth_server', AssistantOAuthServer::class)->args([
        service($id . 'oauth_storage'),
        service($id . 'urls'),
        service('mcp.psr17_factory'),
        service('mcp.psr17_factory'),
        param('kernel.secret'),
    ]);

    $services->set($id . 'admin', SignedInAdmin::class)->args([
        service('security.token_storage'),
        service('security.authorization_checker'),
        service('doctrine.orm.entity_manager'),
        '$userClass' => null,
    ]);
    $services->set(AuthorizeAction::class)->args([service($id . 'authorize_limiter'), service($id . 'metadata_fetcher'), service($id . 'requests'), service($id . 'urls')])->tag('controller.service_arguments');
    $services->set(TokenAction::class)->args([service($id . 'token_limiter'), service($id . 'oauth_server')])->tag('controller.service_arguments');
    $services->set(DiscoveryAction::class)->args([service($id . 'urls')])->tag('controller.service_arguments');
    $services->set(AuthorizationRequestAction::class)->args([
        service($id . 'admin'),
        service($id . 'requests'),
        service($id . 'allowed_hosts'),
        service($id . 'connections'),
        service($id . 'csrf_tokens'),
        service($id . 'oauth_server'),
        service($id . 'live_changes_grant'),
    ])->tag('controller.service_arguments');
    $services->set(ConnectionsAction::class)->args([
        service($id . 'admin'),
        service($id . 'allowed_hosts'),
        service($id . 'connections'),
        service($id . 'csrf_tokens'),
        service($id . 'urls'),
        service('router'),
        service($id . 'live_changes_grant'),
    ])->tag('controller.service_arguments');
    $services->set('silverback.api_components.security.attempt_counter', AttemptCounter::class)->args([service('doctrine'), service('clock')]);
    $services->alias(AttemptCounter::class, 'silverback.api_components.security.attempt_counter');
    $services->set($id . 'password_attempt_limiter', PasswordAttemptLimiter::class)->args([service('silverback.api_components.security.attempt_counter')]);
    $services->set($id . 'live_changes_grant', LiveChangesGrant::class)->args([
        service(PublishableStatusChecker::class),
        service('security.user_password_hasher'),
        service($id . 'password_attempt_limiter'),
        param(LiveChanges::PARAMETER),
    ]);

    $services->set($id . 'challenge', SignInChallenge::class)->args([service($id . 'urls')]);
    $services->set($id . 'authenticator', AssistantAuthenticator::class)->args([service($id . 'connections'), service($id . 'challenge')]);
    $services->set($id . 'request_listener', SignInRequestListener::class)
        ->args([service('security.token_storage'), service('security.authorization_checker'), service($id . 'challenge')])
        ->tag('kernel.event_listener', ['event' => KernelEvents::REQUEST, 'method' => 'onKernelRequest', 'priority' => 5])
        ->tag('kernel.event_listener', ['event' => KernelEvents::RESPONSE, 'method' => 'onKernelResponse', 'priority' => -10]);
    $services->set($id . 'user_association_listener', UserAssociationListener::class)
        ->args(['$userClass' => null])
        ->tag('doctrine.event_listener', ['event' => Events::loadClassMetadata]);
    $services->set($id . 'account_change_listener', AccountChangeListener::class)
        ->args([service_locator(['connections' => service($id . 'connections')])])
        ->tag('doctrine.event_listener', ['event' => Events::postUpdate]);

    $services->set('silverback.api_components.command.purge_assistant_connections', PurgeAssistantConnectionsCommand::class)
        ->args([service($id . 'connections')])
        ->tag('console.command', ['command' => PurgeAssistantConnectionsCommand::NAME]);
};
