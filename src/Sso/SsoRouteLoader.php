<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Sso;

use Silverback\ApiComponentsBundle\Sso\Action\CallbackAction;
use Silverback\ApiComponentsBundle\Sso\Action\IdentitiesAction;
use Silverback\ApiComponentsBundle\Sso\Action\ProvidersAction;
use Silverback\ApiComponentsBundle\Sso\Action\StartAction;
use Symfony\Component\DependencyInjection\Config\ContainerParametersResource;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

final readonly class SsoRouteLoader
{
    public const string ENABLED_PARAMETER = 'silverback.api_components.sso.enabled';
    public const string PROVIDERS = 'api_components_sso_providers';
    public const string PROVIDERS_PATH = '/sso/providers';
    public const string START = 'api_components_sso_start';
    public const string CALLBACK = 'api_components_sso_callback';
    public const string LINK = 'api_components_sso_link';
    public const string REAUTHENTICATE = 'api_components_sso_reauthenticate';
    public const string IDENTITIES = 'api_components_sso_identities';
    public const string UNLINK = 'api_components_sso_unlink';

    private const array PROVIDER = ['provider' => '[a-z][a-z0-9_-]{0,31}'];

    public function __construct(private bool $isEnabled)
    {
    }

    public function load(): RouteCollection
    {
        $collection = new RouteCollection();
        $collection->addResource(new ContainerParametersResource([self::ENABLED_PARAMETER => $this->isEnabled]));
        $routes = [self::PROVIDERS => ['GET', self::PROVIDERS_PATH, ProvidersAction::class, []]];
        if ($this->isEnabled) {
            $routes += [
                self::START => ['GET', '/sso/{provider}/start', StartAction::class, self::PROVIDER],
                self::CALLBACK => ['GET', '/sso/{provider}/callback', CallbackAction::class, self::PROVIDER],
                self::LINK => ['POST', '/sso/{provider}/link', StartAction::class . '::link', self::PROVIDER],
                self::REAUTHENTICATE => ['POST', '/sso/{provider}/reauthenticate', StartAction::class . '::reauthenticate', self::PROVIDER],
                self::IDENTITIES => ['GET', '/sso/identities', IdentitiesAction::class . '::list', []],
                self::UNLINK => ['POST', '/sso/identities/{provider}/unlink', IdentitiesAction::class . '::unlink', self::PROVIDER],
            ];
        }
        foreach ($routes as $name => [$method, $path, $controller, $requirements]) {
            $collection->add($name, new Route($path, ['_controller' => $controller, '_format' => 'json'], $requirements, methods: [$method]));
        }

        return $collection;
    }
}
