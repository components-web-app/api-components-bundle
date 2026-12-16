<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\HttpCache\Warm;

use ApiPlatform\Metadata\IriConverterInterface;
use ApiPlatform\Metadata\Operation;
use Silverback\ApiComponentsBundle\ApiResource\ResourceManifest;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentGroup;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentPosition;
use Silverback\ApiComponentsBundle\Entity\Core\Layout;
use Silverback\ApiComponentsBundle\Entity\Core\Page;
use Silverback\ApiComponentsBundle\Entity\Core\Route;
use Silverback\ApiComponentsBundle\HttpCache\Warm\WarmResources;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyComponent;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\PageData;
use Symfony\Component\Routing\Loader\ClosureLoader;
use Symfony\Component\Routing\Route as SymfonyRoute;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\Router;

final class TestWarmResources
{
    public static function create(string $prefix = '/_api'): WarmResources
    {
        $iriConverter = new class($prefix) implements IriConverterInterface {
            public function __construct(private readonly string $prefix)
            {
            }

            public function getResourceFromIri(string $iri, array $context = [], ?Operation $operation = null): object
            {
                throw new \LogicException('Not expected.');
            }

            public function getIriFromResource(object|string $resource, int $referenceType = 1, ?Operation $operation = null, array $context = []): string
            {
                return $resource instanceof Route
                    ? $this->prefix . '/_/routes/' . preg_replace('/%([0-9A-Fa-f]{2})/', '%25$1', (string) $resource->getPath())
                    : $this->prefix . '/_/resource_manifest/' . $context['uri_variables']['id'];
            }
        };

        $routes = new RouteCollection();
        foreach ([
            'routes' => ['/_/routes/{id}', Route::class],
            'manifests' => ['/_/resource_manifest/{id}', ResourceManifest::class],
            'pages' => ['/_/pages/{id}', Page::class],
            'layouts' => ['/_/layouts/{id}', Layout::class],
            'layout_collection' => ['/_/layouts', Layout::class],
            'groups' => ['/_/component_groups/{id}', ComponentGroup::class],
            'positions' => ['/_/component_positions/{id}', ComponentPosition::class],
            'page_data' => ['/page_data/{type}/{id}', PageData::class],
            'components' => ['/component/{type}/{id}', DummyComponent::class],
        ] as $name => [$path, $class]) {
            $routes->add($name, new SymfonyRoute($prefix . $path, ['_api_resource_class' => $class], ['id' => '.+']));
        }

        return new WarmResources($iriConverter, new Router(new ClosureLoader(), static fn (): RouteCollection => $routes));
    }
}
