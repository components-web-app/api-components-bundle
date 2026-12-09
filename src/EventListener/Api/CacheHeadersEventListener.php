<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\EventListener\Api;

use Silverback\ApiComponentsBundle\AttributeReader\PublishableAttributeReader;
use Silverback\ApiComponentsBundle\DataProvider\PageDataProvider;
use Silverback\ApiComponentsBundle\Helper\Publishable\PublishableStatusChecker;
use Silverback\ApiComponentsBundle\Helper\Route\RouteLiveResolver;
use Silverback\ApiComponentsBundle\Repository\Core\RouteRepository;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * @author Daniel West <daniel@silverback.is>
 */
final class CacheHeadersEventListener
{
    public const string NEXT_PUBLICATION_ATTRIBUTE = '_cwa_next_hidden_publication';

    private readonly PublishableAttributeReader $publishableAttributeReader;

    /**
     * @param array<class-string> $personalisedResourceClasses
     * @param array<class-string> $scheduledExpiryResourceClasses
     */
    public function __construct(
        private readonly TokenStorageInterface $tokenStorage,
        PublishableStatusChecker $publishableStatusChecker,
        private readonly RouteRepository $routeRepository,
        private readonly RouteLiveResolver $routeLiveResolver,
        private readonly array $personalisedResourceClasses = [],
        private readonly array $scheduledExpiryResourceClasses = [],
    ) {
        $this->publishableAttributeReader = $publishableStatusChecker->getAttributeReader();
    }

    public function onPostRespond(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        if (!$request->isMethodCacheable()) {
            return;
        }

        $response = $event->getResponse();

        if (
            true === $request->attributes->get(UnpublishedRouteExceptionListener::REQUEST_ATTRIBUTE)
            || true === $request->attributes->get(PageDataProvider::UNRESOLVED_PATH_ATTRIBUTE)
        ) {
            $this->markNeverStored($response);

            return;
        }

        $resourceClass = $request->attributes->get('_api_resource_class');
        if (!\is_string($resourceClass)) {
            return;
        }

        if ($this->isAuthenticated()) {
            if ($this->isPersonalisableResource($resourceClass)) {
                $this->markNeverStored($response);
            }

            return;
        }

        $this->capAtNextPublicationChange($request, $response, $resourceClass);
    }

    private function markNeverStored(Response $response): void
    {
        $response->setPrivate();
        $response->headers->removeCacheControlDirective('s-maxage');
        $response->headers->addCacheControlDirective('no-store');
    }

    private function capAtNextPublicationChange(Request $request, Response $response, string $resourceClass): void
    {
        if (!$response->isSuccessful()) {
            return;
        }

        $this->expireAt($response, $request->attributes->get(self::NEXT_PUBLICATION_ATTRIBUTE));
        $this->expireAt($response, $this->routeLiveResolver->getNextLiveUntil());

        $sharedMaxAge = $response->headers->getCacheControlDirective('s-maxage');
        $maxAge = $response->headers->getCacheControlDirective('max-age');
        if (null === $sharedMaxAge && null === $maxAge) {
            return;
        }

        $now = new \DateTimeImmutable();
        $next = $this->findNextTransition($response, $resourceClass, $now);
        if (null === $next) {
            return;
        }

        $seconds = max(0, $next->getTimestamp() - $now->getTimestamp());

        if (null !== $sharedMaxAge && (int) $sharedMaxAge > $seconds) {
            $response->headers->addCacheControlDirective('s-maxage', (string) $seconds);
        }
        if (null !== $maxAge && (int) $maxAge > $seconds) {
            $response->headers->addCacheControlDirective('max-age', (string) $seconds);
        }
    }

    private function expireAt(Response $response, mixed $moment): void
    {
        if (!$moment instanceof \DateTimeInterface) {
            return;
        }

        $expires = $response->getExpires();
        if (null === $expires || $expires > $moment) {
            $response->setExpires($moment);
        }
    }

    private function findNextTransition(Response $response, string $resourceClass, \DateTimeImmutable $now): ?\DateTimeInterface
    {
        $transitions = [];

        $expires = $response->getExpires();
        if ($expires && $expires > $now) {
            $transitions[] = $expires;
        }

        if ($this->isScheduledExpiryResource($resourceClass)) {
            $nextScheduledChange = $this->routeRepository->findNextScheduledChange($now);
            if (null !== $nextScheduledChange) {
                $transitions[] = $nextScheduledChange;
            }
        }

        return $transitions ? min($transitions) : null;
    }

    private function isScheduledExpiryResource(string $resourceClass): bool
    {
        foreach ($this->scheduledExpiryResourceClasses as $affectedClass) {
            if (is_a($resourceClass, $affectedClass, true)) {
                return true;
            }
        }

        return false;
    }

    private function isPersonalisableResource(string $resourceClass): bool
    {
        foreach ($this->personalisedResourceClasses as $affectedClass) {
            if (is_a($resourceClass, $affectedClass, true)) {
                return true;
            }
        }

        return $this->publishableAttributeReader->isConfigured($resourceClass);
    }

    private function isAuthenticated(): bool
    {
        $token = $this->tokenStorage->getToken();

        return null !== $token && $token->getUser() instanceof UserInterface;
    }
}
