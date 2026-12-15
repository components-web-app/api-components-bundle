<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Serializer\Normalizer;

use ApiPlatform\Metadata\IriConverterInterface;
use ApiPlatform\Metadata\ResourceAccessCheckerInterface;
use Silverback\ApiComponentsBundle\Entity\Core\Route;
use Silverback\ApiComponentsBundle\Helper\Route\RouteLiveResolver;
use Silverback\ApiComponentsBundle\HttpCache\CwaTagCollector;
use Silverback\ApiComponentsBundle\Security\Voter\RouteVoter;
use Silverback\ApiComponentsBundle\Serializer\Normalizer\Trait\ManifestDepthGroupTrait;
use Silverback\ApiComponentsBundle\Serializer\ResourceMetadata\ResourceMetadataProvider;
use Symfony\Component\Serializer\Exception\CircularReferenceException;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use Symfony\Component\Serializer\Normalizer\NormalizerAwareInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerAwareTrait;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * @author Daniel West <daniel@silverback.is>
 */
class RouteNormalizer implements NormalizerInterface, NormalizerAwareInterface
{
    use ManifestDepthGroupTrait;
    use NormalizerAwareTrait;

    private const ALREADY_CALLED = 'ROUTE_NORMALIZER_ALREADY_CALLED';

    public function __construct(
        private readonly RouteLiveResolver $routeLiveResolver,
        private readonly ResourceAccessCheckerInterface $resourceAccessChecker,
        private readonly string $publicationPermission,
        private readonly ?ResourceMetadataProvider $resourceMetadataProvider = null,
        private readonly ?IriConverterInterface $iriConverter = null,
    ) {
    }

    /**
     * @param Route      $object
     * @param mixed|null $format
     */
    public function normalize($object, $format = null, array $context = []): float|array|\ArrayObject|bool|int|string|null
    {
        $context[self::ALREADY_CALLED] = true;

        $finalRoute = $object;

        $redirectedRoutes = [$finalRoute->getId()];
        while ($nextRedirect = $finalRoute->getRedirect()) {
            if (!$nextRedirect->getId()) {
                break;
            }
            if (\in_array($nextRedirect->getId(), $redirectedRoutes, true)) {
                throw new CircularReferenceException(\sprintf('The redirect routes result in a circular reference: %s', implode(' -> ', $redirectedRoutes)));
            }
            $redirectedRoutes[] = $nextRedirect->getId();
            $finalRoute = $nextRedirect;
        }

        $isRedirect = $finalRoute !== $object;
        $mayReadUnpublished = $this->mayReadUnpublished();

        if ($mayReadUnpublished && $this->resourceMetadataProvider) {
            $resourceMetadata = $this->resourceMetadataProvider->findResourceMetadata($object);
            $resourceMetadata->setEffectiveLiveAt($this->routeLiveResolver->resolveEffectiveLiveAt($object)?->format(\DateTimeInterface::ATOM));
            $resourceMetadata->setEffectiveLiveUntil($this->routeLiveResolver->resolveEffectiveLiveUntil($object)?->format(\DateTimeInterface::ATOM));
        }
        $propagateTarget = $isRedirect && ($mayReadUnpublished || $this->mayRead($finalRoute));

        $isManifest = $context[CwaTagCollector::MANIFEST_CONTEXT_KEY] ?? false;
        if ($isManifest && $isRedirect && !$propagateTarget && isset($context['resources']) && $this->iriConverter) {
            $targetIri = $this->iriConverter->getIriFromResource($finalRoute);
            $context['resources'][$targetIri] = $targetIri;
        }

        $normalized = $this->normalizer->normalize($object, $format, $context);

        if ($propagateTarget && \is_array($normalized)) {
            $normalized = $this->withTargetRoutables($normalized, $object, $finalRoute, $format, $context);
        }

        if ($isRedirect && \is_array($normalized) && !$isManifest) {
            $normalized['redirectPath'] = $finalRoute->getPath();
        }

        if (!$mayReadUnpublished && \is_array($normalized) && \array_key_exists('redirectedFrom', $normalized)) {
            $unreadablePaths = [];
            $visited = [];
            $this->collectUnreadablePaths($object, $unreadablePaths, $visited);
            $normalized = $this->pruneRedirectedFrom($normalized, $unreadablePaths);
        }

        return $normalized;
    }

    private function withTargetRoutables(array $normalized, Route $route, Route $target, ?string $format, array $context): array
    {
        $attributes = [];
        if (null === $route->getPage()) {
            $attributes[] = 'page';
        }
        if (null === $route->getPageData()) {
            $attributes[] = 'pageData';
        }
        if ([] === $attributes) {
            return $normalized;
        }

        [$normalizedTarget, $targetResources] = $this->normalizeTarget($target, $format, $context, $attributes);

        if (isset($context['resources'])) {
            $targetIri = $this->iriConverter?->getIriFromResource($target);
            foreach ($targetResources as $iri) {
                if ($iri !== $targetIri) {
                    $context['resources'][$iri] = $iri;
                }
            }
        }

        if (\is_array($normalized['associatedResources'] ?? null)) {
            $normalized['associatedResources'] = $route->associatedResourcesFor($route->getPage() ?? $target->getPage(), $route->getPageData() ?? $target->getPageData());
        }

        if (\is_array($normalizedTarget)) {
            foreach ($attributes as $attribute) {
                if (\array_key_exists($attribute, $normalizedTarget)) {
                    $normalized[$attribute] = $normalizedTarget[$attribute];
                }
            }
        }

        return $normalized;
    }

    /**
     * @param list<string> $attributes
     *
     * @return array{0: mixed, 1: array<string, string>}
     */
    private function normalizeTarget(Route $target, ?string $format, array $context, array $attributes): array
    {
        $resources = new \ArrayObject();
        unset($context['resources']);
        $context['resources'] = $resources;
        $context[AbstractNormalizer::ATTRIBUTES] = $attributes;

        return [$this->normalizer->normalize($target, $format, $context), $resources->getArrayCopy()];
    }

    public function supportsNormalization($data, $format = null, $context = []): bool
    {
        return !isset($context[self::ALREADY_CALLED]) && $data instanceof Route;
    }

    public function getSupportedTypes(?string $format): array
    {
        return [Route::class => false];
    }

    private function mayReadUnpublished(): bool
    {
        return $this->resourceAccessChecker->isGranted(Route::class, $this->publicationPermission);
    }

    private function mayRead(Route $route): bool
    {
        return $this->resourceAccessChecker->isGranted(Route::class, \sprintf("is_granted('%s', object)", RouteVoter::READ_ROUTE), ['object' => $route]);
    }

    /**
     * @param array<string, true> $paths
     * @param array<string, true> $visited
     */
    private function collectUnreadablePaths(Route $route, array &$paths, array &$visited): void
    {
        foreach ($route->getRedirectedFrom() as $redirectedFrom) {
            $id = $redirectedFrom->getId()?->toString();
            if (null !== $id) {
                if (isset($visited[$id])) {
                    continue;
                }
                $visited[$id] = true;
            }
            if (!$this->mayRead($redirectedFrom)) {
                $paths[$redirectedFrom->getPath()] = true;
            }
            $this->collectUnreadablePaths($redirectedFrom, $paths, $visited);
        }
    }

    /**
     * @param array<string, true> $unreadablePaths
     */
    private function pruneRedirectedFrom(array $node, array $unreadablePaths): array
    {
        if (!isset($node['redirectedFrom']) || !\is_array($node['redirectedFrom'])) {
            return $node;
        }

        $kept = [];
        foreach ($node['redirectedFrom'] as $child) {
            if (!\is_array($child)) {
                $kept[] = $child;
                continue;
            }
            if (isset($child['path']) && isset($unreadablePaths[$child['path']])) {
                continue;
            }
            $kept[] = $this->pruneRedirectedFrom($child, $unreadablePaths);
        }
        $node['redirectedFrom'] = $kept;

        return $node;
    }
}
