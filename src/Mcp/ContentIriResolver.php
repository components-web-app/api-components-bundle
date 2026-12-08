<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Mcp;

use ApiPlatform\Metadata\Exception\ExceptionInterface as ApiPlatformExceptionInterface;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\IriConverterInterface;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\Factory\ResourceNameCollectionFactoryInterface;
use ApiPlatform\Metadata\UrlGeneratorInterface;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractComponent;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractPageData;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentGroup;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentPosition;
use Silverback\ApiComponentsBundle\Entity\Core\Layout;
use Silverback\ApiComponentsBundle\Entity\Core\Page;
use Silverback\ApiComponentsBundle\Entity\Core\Route;
use Silverback\ApiComponentsBundle\Exception\InvalidArgumentException;
use Silverback\ApiComponentsBundle\Utility\ApiResourceRouteFinder;

final readonly class ContentIriResolver
{
    private const array CONTENT_CLASSES = [
        Page::class,
        AbstractPageData::class,
        Layout::class,
        ComponentGroup::class,
        ComponentPosition::class,
        AbstractComponent::class,
        Route::class,
    ];

    public function __construct(
        private ApiResourceRouteFinder $routeFinder,
        private IriConverterInterface $iriConverter,
        private ResourceNameCollectionFactoryInterface $resourceNameCollectionFactory,
        private ResourceMetadataCollectionFactoryInterface $resourceMetadataCollectionFactory,
    ) {
    }

    /**
     * @param class-string ...$classes
     */
    public function assertItem(string $iri, string ...$classes): void
    {
        $classes = $classes ?: self::CONTENT_CLASSES;
        if (!$this->isItem($iri, $classes)) {
            throw $this->notFound($iri, $classes);
        }
    }

    /**
     * @template T of object
     *
     * @param class-string<T> ...$classes
     *
     * @return T
     */
    public function resource(string $iri, string ...$classes): object
    {
        $this->assertItem($iri, ...$classes);

        try {
            $resource = $this->iriConverter->getResourceFromIri($iri);
        } catch (ApiPlatformExceptionInterface) {
            throw $this->notFound($iri, $classes);
        }

        foreach ($classes as $class) {
            if ($resource instanceof $class) {
                return $resource;
            }
        }

        throw $this->notFound($iri, $classes);
    }

    /**
     * @param class-string $class
     */
    public function collection(string $class): string
    {
        return (string) $this->iriConverter->getIriFromResource($class, UrlGeneratorInterface::ABS_PATH, (new GetCollection())->withClass($class));
    }

    public function iri(object $resource): string
    {
        return (string) $this->iriConverter->getIriFromResource($resource);
    }

    /**
     * @return class-string<AbstractComponent>
     */
    public function componentClass(string $type): string
    {
        $classes = [];
        foreach ($this->resourceNameCollectionFactory->create() as $class) {
            if (is_subclass_of($class, AbstractComponent::class) && !(new \ReflectionClass($class))->isAbstract()) {
                $classes[$this->resourceMetadataCollectionFactory->create($class)[0]->getShortName()][] = $class;
            }
        }

        if (1 !== \count($classes[$type] ?? [])) {
            ksort($classes);
            throw new ToolRefusedException(\sprintf('"%s" is not a component type. The types are %s.', $type, implode(', ', array_keys($classes))));
        }

        return $classes[$type][0];
    }

    /**
     * @param array<class-string> $classes
     */
    private function isItem(string $iri, array $classes): bool
    {
        if (!str_starts_with($iri, '/') || false !== strpbrk($iri, '?#')) {
            return false;
        }

        try {
            $parameters = $this->routeFinder->findByIri($iri);
        } catch (InvalidArgumentException) {
            return false;
        }

        $resourceClass = $parameters['_api_resource_class'];
        foreach ($classes as $class) {
            if (is_a($resourceClass, $class, true)) {
                return $this->resourceMetadataCollectionFactory->create($resourceClass)->getOperation(null, false, true)->getName() === ($parameters['_api_operation_name'] ?? null);
            }
        }

        return false;
    }

    /**
     * @param array<class-string> $classes
     */
    private function notFound(string $iri, array $classes): ToolRefusedException
    {
        $names = array_map(static fn (string $class): string => str_replace('Abstract', '', (new \ReflectionClass($class))->getShortName()), $classes);

        return new ToolRefusedException(\sprintf('"%s" is not the @id of an existing %s.', $iri, implode(' or ', $names)), 404);
    }
}
