<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Mcp;

use ApiPlatform\Metadata\Exception\ExceptionInterface as ApiPlatformExceptionInterface;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\IriConverterInterface;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\Factory\ResourceNameCollectionFactoryInterface;
use ApiPlatform\Metadata\UrlGeneratorInterface;
use Cwa\ApiBundle\Entity\Core\AbstractComponent;
use Cwa\ApiBundle\Entity\Core\AbstractPageData;
use Cwa\ApiBundle\Exception\InvalidArgumentException;
use Cwa\ApiBundle\Helper\ApiResourceRouteFinder;

final readonly class ContentIriResolver
{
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
        $classes = $classes ?: ContentClasses::ALL;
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

    public function assertListsContent(string $resourceIri): void
    {
        try {
            $resourceClass = $this->routeFinder->findByIri($resourceIri)['_api_resource_class'];
        } catch (InvalidArgumentException) {
            return;
        }

        if (!ContentClasses::contain($resourceClass)) {
            throw new ToolRefusedException(\sprintf('resourceIri: "%s" does not list site content, so an assistant cannot use it. An admin can add this listing in the CMS.', $resourceIri), 403);
        }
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
        return $this->classOf($type, AbstractComponent::class, 'component');
    }

    /**
     * @return class-string<AbstractPageData>
     */
    public function pageDataClass(string $type): string
    {
        return $this->classOf($type, AbstractPageData::class, 'page data');
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $base
     *
     * @return array<string, class-string<T>>
     */
    public function types(string $base): array
    {
        return array_map(static fn (array $classes): string => $classes[0], array_filter($this->classes($base), static fn (array $classes): bool => 1 === \count($classes)));
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $base
     *
     * @return class-string<T>
     */
    private function classOf(string $type, string $base, string $kind): string
    {
        return $this->types($base)[$type] ?? throw new ToolRefusedException(\sprintf('"%s" is not a %s type. The types are %s.', $type, $kind, implode(', ', array_keys($this->classes($base)))));
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $base
     *
     * @return array<string, non-empty-list<class-string<T>>>
     */
    private function classes(string $base): array
    {
        $classes = [];
        foreach ($this->resourceNameCollectionFactory->create() as $class) {
            if (is_subclass_of($class, $base) && !(new \ReflectionClass($class))->isAbstract()) {
                $classes[$this->resourceMetadataCollectionFactory->create($class)[0]->getShortName()][] = $class;
            }
        }
        ksort($classes);

        return $classes;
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
        $names = array_map(ContentClasses::nameOf(...), $classes);

        return new ToolRefusedException(\sprintf('"%s" is not the @id of an existing %s.', $iri, implode(' or ', $names)), 404);
    }
}
