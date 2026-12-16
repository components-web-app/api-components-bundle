<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\HttpCache\Warm;

use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\IriConverterInterface;
use ApiPlatform\Metadata\UrlGeneratorInterface;
use Silverback\ApiComponentsBundle\ApiResource\ResourceManifest;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractComponent;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractPageData;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentGroup;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentPosition;
use Silverback\ApiComponentsBundle\Entity\Core\Layout;
use Silverback\ApiComponentsBundle\Entity\Core\Page;
use Silverback\ApiComponentsBundle\Entity\Core\Route;
use Symfony\Component\Routing\Exception\ExceptionInterface as RoutingExceptionInterface;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouterInterface;

/**
 * @author Daniel West <daniel@silverback.is>
 */
final class WarmResources
{
    private const array TYPES = [
        Route::class => ModuleRequestHeaders::ROUTE,
        Page::class => ModuleRequestHeaders::PAGE,
        Layout::class => ModuleRequestHeaders::LAYOUT,
        AbstractPageData::class => ModuleRequestHeaders::PAGE_DATA,
        ComponentGroup::class => ModuleRequestHeaders::COMPONENT_GROUP,
        ComponentPosition::class => ModuleRequestHeaders::COMPONENT_POSITION,
        AbstractComponent::class => ModuleRequestHeaders::COMPONENT,
    ];
    private const string SAMPLE_ID = 'cwa-warm-sample';

    private ?UrlMatcher $matcher = null;

    private ?string $routeIriPrefix = null;

    private ?string $manifestIriPrefix = null;

    public function __construct(
        private readonly IriConverterInterface $iriConverter,
        private readonly RouterInterface $router,
    ) {
    }

    public function routeIri(string $path): string
    {
        return $this->iriConverter->getIriFromResource((new Route())->setPath($path), UrlGeneratorInterface::ABS_PATH, null, ['uri_variables' => ['id' => 'id']]);
    }

    public function routePath(string $iri): ?string
    {
        $prefix = $this->routeIriPrefix();

        return str_starts_with($iri, $prefix) ? substr($iri, \strlen($prefix)) : null;
    }

    public function manifestIri(string $routePath): string
    {
        return $this->manifestIriPrefix() . $routePath;
    }

    public function type(string $iri): ?string
    {
        $this->matcher ??= new UrlMatcher($this->router->getRouteCollection(), new RequestContext());
        try {
            $resourceClass = $this->matcher->match((string) parse_url($iri, \PHP_URL_PATH))['_api_resource_class'] ?? null;
        } catch (RoutingExceptionInterface) {
            return null;
        }

        foreach (self::TYPES as $class => $type) {
            if (\is_string($resourceClass) && is_a($resourceClass, $class, true)) {
                return $type;
            }
        }

        return null;
    }

    private function routeIriPrefix(): string
    {
        return $this->routeIriPrefix ??= substr($this->routeIri('/' . self::SAMPLE_ID), 0, -\strlen('/' . self::SAMPLE_ID));
    }

    private function manifestIriPrefix(): string
    {
        return $this->manifestIriPrefix ??= substr($this->iriConverter->getIriFromResource(ResourceManifest::class, UrlGeneratorInterface::ABS_PATH, (new Get())->withClass(ResourceManifest::class), ['uri_variables' => ['id' => self::SAMPLE_ID]]), 0, -\strlen(self::SAMPLE_ID));
    }
}
