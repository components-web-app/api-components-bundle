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

use ApiPlatform\Metadata\ResourceAccessCheckerInterface;
use Silverback\ApiComponentsBundle\Entity\Core\Route;
use Silverback\ApiComponentsBundle\Entity\Utility\LinkInterface;
use Silverback\ApiComponentsBundle\EventListener\Api\CacheHeadersEventListener;
use Silverback\ApiComponentsBundle\Helper\Route\RouteLiveResolver;
use Silverback\ApiComponentsBundle\Mercure\AnonymousResourceReader;
use Silverback\ApiComponentsBundle\Security\Voter\RouteVoter;
use Silverback\ApiComponentsBundle\Serializer\Normalizer\Trait\ObjectStackTrait;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\Normalizer\NormalizerAwareInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerAwareTrait;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

final class LinkNormalizer implements NormalizerInterface, NormalizerAwareInterface
{
    use NormalizerAwareTrait;
    use ObjectStackTrait;

    public const string URL = 'url';

    private const string ALREADY_CALLED = 'LINK_NORMALIZER_ALREADY_CALLED';

    public function __construct(
        private readonly ResourceAccessCheckerInterface $resourceAccessChecker,
        private readonly RouteLiveResolver $routeLiveResolver,
        private readonly RequestStack $requestStack,
    ) {
    }

    /**
     * @param LinkInterface $object
     * @param mixed|null    $format
     */
    public function normalize($object, $format = null, array $context = []): float|array|\ArrayObject|bool|int|string|null
    {
        $normalized = $this->normalizer->normalize($object, $format, self::withObjectBeingNormalized($object, $context));
        if (!\is_array($normalized) || (!\array_key_exists('route', $normalized) && !\array_key_exists('rawPath', $normalized))) {
            return $normalized;
        }

        $route = $object->route;
        $readableRoute = null === $route || $this->mayRead($route) ? $route : null;
        if (null !== $route && null === $readableRoute) {
            $this->recordGoLive($route);
        }

        $skipNull = (bool) ($context[AbstractObjectNormalizer::SKIP_NULL_VALUES] ?? false);
        if (\array_key_exists('route', $normalized) && null === $readableRoute) {
            $normalized = self::withValue($normalized, 'route', null, $skipNull);
        }

        $rawPath = $object->rawPath;

        return self::withValue($normalized, self::URL, null !== $rawPath && '' !== $rawPath ? $rawPath : $readableRoute?->getPath(), $skipNull);
    }

    public function supportsNormalization($data, $format = null, $context = []): bool
    {
        return $data instanceof LinkInterface && !self::isBeingNormalized($data, $context);
    }

    public function getSupportedTypes(?string $format): array
    {
        return [LinkInterface::class => false];
    }

    /**
     * @param array<string, mixed> $normalized
     *
     * @return array<string, mixed>
     */
    private static function withValue(array $normalized, string $key, ?string $value, bool $skipNull): array
    {
        if (null === $value && $skipNull) {
            unset($normalized[$key]);

            return $normalized;
        }
        $normalized[$key] = $value;

        return $normalized;
    }

    private function mayRead(Route $route): bool
    {
        return $this->resourceAccessChecker->isGranted(Route::class, \sprintf("is_granted('%s', object)", RouteVoter::READ_ROUTE), ['object' => $route]);
    }

    private function recordGoLive(Route $route): void
    {
        if ($this->requestStack->getCurrentRequest()?->attributes->getBoolean(AnonymousResourceReader::REQUEST_ATTRIBUTE)) {
            return;
        }

        $request = $this->requestStack->getMainRequest();
        $liveAt = $this->routeLiveResolver->resolveEffectiveLiveAt($route);
        if (null === $request || null === $liveAt || $liveAt <= new \DateTimeImmutable()) {
            return;
        }

        $recorded = $request->attributes->get(CacheHeadersEventListener::NEXT_PUBLICATION_ATTRIBUTE);
        if (!$recorded instanceof \DateTimeInterface || $liveAt < $recorded) {
            $request->attributes->set(CacheHeadersEventListener::NEXT_PUBLICATION_ATTRIBUTE, $liveAt);
        }
    }
}
