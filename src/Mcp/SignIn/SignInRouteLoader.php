<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Mcp\SignIn;

use Silverback\ApiComponentsBundle\Mcp\SignIn\Action\AuthorizationRequestAction;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Action\AuthorizeAction;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Action\ConnectionsAction;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Action\DiscoveryAction;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Action\TokenAction;
use Symfony\Component\DependencyInjection\Config\ContainerParametersResource;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

final readonly class SignInRouteLoader
{
    public const string ENABLED_PARAMETER = 'silverback.api_components.mcp.sign_in.enabled';
    public const string ROUTE_ATTRIBUTE = '_cwa_assistant_sign_in';
    public const string AUTHORIZE = 'api_components_assistant_authorize';
    public const string AUTHORIZE_PATH = '/_/assistant_oauth/authorize';
    public const string TOKEN = 'api_components_assistant_token';
    public const string REQUEST = 'api_components_assistant_request';
    public const string DECISION = 'api_components_assistant_decision';
    public const string CONNECTION = 'api_components_assistant_connection';
    public const string CONNECTIONS = 'api_components_assistant_connections';
    public const string ALLOWED_HOST = 'api_components_assistant_allowed_host';
    public const string RESOURCE_METADATA_PATH = '/.well-known/oauth-protected-resource';
    public const string SERVER_METADATA_PATH = '/.well-known/oauth-authorization-server';

    private const array UUID = ['id' => '[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}'];
    private const array REQUEST_ID = ['id' => '[A-Za-z0-9_-]+'];

    public function __construct(private bool $isEnabled)
    {
    }

    public function load(): RouteCollection
    {
        return $this->collection([
            self::AUTHORIZE => ['GET', self::AUTHORIZE_PATH, AuthorizeAction::class, []],
            self::TOKEN => ['POST', '/_/assistant_oauth/token', TokenAction::class, []],
            self::REQUEST => ['GET', '/_/assistant_authorization_requests/{id}', AuthorizationRequestAction::class . '::read', self::REQUEST_ID],
            self::DECISION => ['POST', '/_/assistant_authorization_requests/{id}/decision', AuthorizationRequestAction::class . '::decide', self::REQUEST_ID],
            self::CONNECTIONS => ['GET', '/_/assistant_connections', ConnectionsAction::class . '::read', []],
            self::CONNECTION => ['DELETE', '/_/assistant_connections/{id}', ConnectionsAction::class . '::disconnect', self::UUID],
            'api_components_assistant_connection_update' => ['PATCH', '/_/assistant_connections/{id}', ConnectionsAction::class . '::update', self::UUID],
            'api_components_assistant_allowed_hosts' => ['POST', '/_/assistant_allowed_hosts', ConnectionsAction::class . '::addHost', []],
            self::ALLOWED_HOST => ['DELETE', '/_/assistant_allowed_hosts/{id}', ConnectionsAction::class . '::removeHost', self::UUID],
        ]);
    }

    public function loadDiscovery(): RouteCollection
    {
        return $this->collection([
            'api_components_assistant_resource_metadata' => ['GET', self::RESOURCE_METADATA_PATH . '{path}', DiscoveryAction::class . '::resource', ['path' => '(?:/.*)?']],
            'api_components_assistant_server_metadata' => ['GET', self::SERVER_METADATA_PATH . '{path}', DiscoveryAction::class . '::server', ['path' => '(?:/.*)?']],
        ]);
    }

    /**
     * @param array<string, array{string, string, string, array<string, string>}> $routes
     */
    private function collection(array $routes): RouteCollection
    {
        $collection = new RouteCollection();
        $collection->addResource(new ContainerParametersResource([self::ENABLED_PARAMETER => $this->isEnabled]));
        foreach ($this->isEnabled ? $routes : [] as $name => [$method, $path, $controller, $requirements]) {
            $collection->add($name, new Route($path, ['_controller' => $controller, '_format' => 'json', self::ROUTE_ATTRIBUTE => true], $requirements, methods: [$method]));
        }

        return $collection;
    }
}
