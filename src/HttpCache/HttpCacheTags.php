<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\HttpCache;

use ApiPlatform\Metadata\Exception\InvalidArgumentException;
use ApiPlatform\Metadata\Exception\OperationNotFoundException;
use ApiPlatform\Metadata\Exception\RuntimeException;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\IriConverterInterface;
use ApiPlatform\Metadata\ResourceClassResolverInterface;
use ApiPlatform\Metadata\UrlGeneratorInterface;
use Silverback\ApiComponentsBundle\Entity\Core\Route;

/**
 * @author Daniel West <daniel@silverback.is>
 */
final readonly class HttpCacheTags
{
    /**
     * @param array<class-string> $purgeRenderedHtmlClasses
     */
    public function __construct(
        private IriConverterInterface $iriConverter,
        private ResourceClassResolverInterface $resourceClassResolver,
        private array $purgeRenderedHtmlClasses = [],
        private ?ManifestKeyResolver $manifestKeyResolver = null,
    ) {
    }

    /**
     * @return list<string>
     */
    public function ofResource(object $resource): array
    {
        try {
            $resourceClass = $this->resourceClassResolver->getResourceClass($resource);
        } catch (InvalidArgumentException) {
            return [];
        }

        $tags = [];
        foreach ($this->manifestKeyResolver?->resolve($resource) ?? [] as $iri) {
            $tags[] = CwaTagCollector::MANIFEST_TAG_PREFIX . $iri;
        }

        try {
            $tags[] = $this->iriConverter->getIriFromResource($resourceClass, UrlGeneratorInterface::ABS_PATH, (new GetCollection())->withClass($resourceClass));
        } catch (OperationNotFoundException|InvalidArgumentException) {
            return array_values(array_unique($tags));
        }

        try {
            $tags[] = $this->iriConverter->getIriFromResource($resource);
        } catch (InvalidArgumentException|RuntimeException) {
        }

        return array_values(array_unique($tags));
    }

    public function rendersHtml(object $resource): bool
    {
        try {
            $resourceClass = $this->resourceClassResolver->getResourceClass($resource);
        } catch (InvalidArgumentException) {
            return false;
        }

        foreach ($this->purgeRenderedHtmlClasses as $purgeRenderedHtmlClass) {
            if (is_a($resourceClass, $purgeRenderedHtmlClass, true)) {
                return true;
            }
        }

        return false;
    }

    public function ofRoutePath(string $path): string
    {
        return $this->iriConverter->getIriFromResource((new Route())->setPath($path), UrlGeneratorInterface::ABS_PATH, null, ['uri_variables' => ['id' => 'id']]);
    }
}
