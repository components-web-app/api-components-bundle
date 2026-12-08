<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Mercure;

use ApiPlatform\Metadata\Exception\OperationNotFoundException;
use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\Factory\ResourceNameCollectionFactoryInterface;
use Psr\Log\LoggerInterface;
use Silverback\ApiComponentsBundle\ApiPlatform\Metadata\Resource\ContentWriteSecurityResourceMetadataCollectionFactory;
use Silverback\ApiComponentsBundle\Entity\Core\Route;
use Silverback\ApiComponentsBundle\Entity\Core\SiteConfigParameter;
use Silverback\ApiComponentsBundle\Helper\Publishable\PublishableStatusChecker;
use Silverback\ApiComponentsBundle\Realtime\ApiResource\RealtimeEvent;
use Silverback\ApiComponentsBundle\Utility\MercureCookieDomain;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Mercure\Authorization;
use Symfony\Component\Mercure\Exception\RuntimeException as MercureRuntimeException;
use Symfony\Component\Mercure\HubRegistry;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationCredentialsNotFoundException;

class MercureAuthorization
{
    public const string PRIVATE_UPDATES_SECURITY_EXTRA_PROPERTY = 'mercure_private_updates_security';
    public const string LIVE_TOPIC_SECURITY_EXTRA_PROPERTY = 'mercure_live_topic_security';

    private const string SYMFONY_FORMAT_SUFFIX = '.{_format}';
    private const string URI_TEMPLATE_FORMAT_SUFFIX = '{._format}';
    private const string EMPTY_QUERY = '\\?';
    private const string OPTIONAL_DRAFT_QUERY = '\\?{draft=1}?';
    private const string DRAFT_QUERY = '\\?draft=1';
    private const int BROWSER_COOKIE_LIMIT = 4096;

    public function __construct(
        private readonly ResourceNameCollectionFactoryInterface $resourceNameCollectionFactory,
        private readonly ResourceMetadataCollectionFactoryInterface $resourceMetadataCollectionFactory,
        private readonly PublishableStatusChecker $publishableStatusChecker,
        private readonly RequestContext $requestContext,
        private readonly Authorization $mercureAuthorization,
        private readonly HubRegistry $hubRegistry,
        private readonly RequestStack $requestStack,
        private readonly AuthorizationCheckerInterface $authorizationChecker,
        private readonly RouterInterface $router,
        private readonly int $cookieLifetime,
        private readonly string $cookieSameSite = Cookie::SAMESITE_STRICT,
        private readonly ?string $hubName = null,
        private readonly bool $secureSubscriptions = false,
        private readonly bool $realtimeEnabled = true,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    public function getAuthorizationCookie(): ?Cookie
    {
        $cookie = $this->createWithinHubDomain(function (): Cookie {
            $subscribeTopics = $this->getSubscribeTopics();
            $expiresAt = new \DateTimeImmutable(\sprintf('+%d seconds', $this->cookieLifetime));

            return $this->mercureAuthorization->createCookie($this->requestStack->getCurrentRequest(), ['urlpattern' => $subscribeTopics], null, ['exp' => $expiresAt], $this->hubName);
        });

        if (null !== $cookie) {
            $this->logOversizedCookie($cookie);
        }

        return $cookie;
    }

    public function getClearAuthorizationCookie(): ?Cookie
    {
        return $this->createWithinHubDomain(fn (): Cookie => $this->mercureAuthorization->createClearCookie($this->requestStack->getCurrentRequest(), $this->hubName));
    }

    private function logOversizedCookie(Cookie $cookie): void
    {
        $size = \strlen($cookie->getName() . $cookie->getValue());
        if ($size <= self::BROWSER_COOKIE_LIMIT) {
            return;
        }

        $this->logger?->error('The Mercure subscriber cookie is {size} bytes, over the {limit} bytes browsers accept: they drop it, so the user gets no private real-time updates. Enable Mercure on fewer API resources.', [
            'size' => $size,
            'limit' => self::BROWSER_COOKIE_LIMIT,
        ]);
    }

    /**
     * @param \Closure(): Cookie $create
     */
    private function createWithinHubDomain(\Closure $create): ?Cookie
    {
        try {
            $cookie = $create();
        } catch (MercureRuntimeException $exception) {
            $host = $this->requestStack->getCurrentRequest()?->getHost();
            $hubUrl = $this->hubRegistry->getHub($this->hubName)->getPublicUrl();
            if (null === $host || !MercureCookieDomain::isOutside($host, $hubUrl)) {
                throw $exception;
            }
            $this->logger?->warning('No Mercure subscriber cookie can be set for the host "{host}": it is outside the domain of the hub\'s public URL "{hub_url}", so real-time updates are unavailable on it.', [
                'host' => $host,
                'hub_url' => $hubUrl,
                'exception' => $exception,
            ]);

            return null;
        }

        return $cookie->withSameSite($this->cookieSameSite);
    }

    /**
     * @return list<string>
     */
    public function getSubscribeTopics(): array
    {
        $draftPaths = [];
        $livePaths = [];
        foreach ($this->resourceNameCollectionFactory->create() as $resourceClass) {
            $operation = $this->getMercureResourceOperation($resourceClass);
            if (!$operation || ($this->secureSubscriptions && !$this->isOperationAccessible($operation))) {
                continue;
            }

            $path = $this->getOperationUrlPattern($operation);
            if ($this->isPrivateUpdatesGranted($operation)) {
                $draftPaths[] = $path;
            } elseif ($this->isLiveTopicGranted($operation)) {
                $livePaths[] = $path;
            }
        }

        $origin = $this->buildAbsoluteUrl();
        $topics = [
            ...SubscribeUrlPatterns::create($origin, $draftPaths, self::OPTIONAL_DRAFT_QUERY),
            ...SubscribeUrlPatterns::create($origin, $livePaths, self::EMPTY_QUERY),
        ];

        if (null !== $routePathTopic = $this->getRoutePathDraftTopic()) {
            $topics[] = $routePathTopic;
        }

        if ($this->realtimeEnabled && $this->isRealtimeGranted()) {
            $topics[] = $this->getRealtimeTopic() . self::EMPTY_QUERY;
        }

        return $topics;
    }

    public function getRealtimeTopic(): string
    {
        $operation = $this->resourceMetadataCollectionFactory->create(RealtimeEvent::class)->getOperation(RealtimeEvent::OPERATION_NAME);

        if (!$operation instanceof HttpOperation) {
            throw new \LogicException(\sprintf('The real-time event resource "%s" has no HTTP operation.', RealtimeEvent::class));
        }

        return $this->buildAbsoluteUrl() . $this->getOperationUrlPattern($operation);
    }

    private function isRealtimeGranted(): bool
    {
        try {
            return $this->authorizationChecker->isGranted(new Expression(RealtimeEvent::SECURITY));
        } catch (AuthenticationCredentialsNotFoundException) {
            return false;
        }
    }

    private function getRoutePathDraftTopic(): ?string
    {
        $operation = $this->getMercureResourceOperation(Route::class);
        if (!$operation || ($this->secureSubscriptions && !$this->isOperationAccessible($operation)) || !$this->publishableStatusChecker->isGranted(Route::class)) {
            return null;
        }

        return $this->buildAbsoluteUrl() . preg_replace('/:id$/', '/*', $this->getOperationUrlPattern($operation)) . self::DRAFT_QUERY;
    }

    private function getOperationUrlPattern(HttpOperation $operation): string
    {
        $path = $this->router->getRouteCollection()->get((string) $operation->getName())?->getPath() ?? $operation->getRoutePrefix() . $operation->getUriTemplate();

        foreach ([self::SYMFONY_FORMAT_SUFFIX, self::URI_TEMPLATE_FORMAT_SUFFIX] as $formatSuffix) {
            if (str_ends_with($path, $formatSuffix)) {
                $path = substr($path, 0, -\strlen($formatSuffix));
            }
        }

        return preg_replace('/\{(\w+)\}/', ':$1', $path);
    }

    private function isPrivateUpdatesGranted(HttpOperation $operation): bool
    {
        $resourceClass = (string) $operation->getClass();
        if ($this->isCmsResource($resourceClass)) {
            return $this->publishableStatusChecker->isGranted($resourceClass);
        }

        return $this->isExtraPropertySecurityGranted($operation, self::PRIVATE_UPDATES_SECURITY_EXTRA_PROPERTY);
    }

    private function isLiveTopicGranted(HttpOperation $operation): bool
    {
        if (isset($operation->getExtraProperties()[self::LIVE_TOPIC_SECURITY_EXTRA_PROPERTY])) {
            return $this->isExtraPropertySecurityGranted($operation, self::LIVE_TOPIC_SECURITY_EXTRA_PROPERTY);
        }

        $mercure = $operation->getMercure();

        return $this->isCmsResource((string) $operation->getClass()) && (\is_string($mercure) || (\is_array($mercure) && ($mercure['private'] ?? false)));
    }

    private function isExtraPropertySecurityGranted(HttpOperation $operation, string $extraProperty): bool
    {
        $security = $operation->getExtraProperties()[$extraProperty] ?? null;
        if (!\is_string($security) || preg_match('/\b(?:object|subject)\b/', $security)) {
            return false;
        }

        try {
            return $this->authorizationChecker->isGranted(new Expression($security));
        } catch (\Throwable) {
            return false;
        }
    }

    private function isCmsResource(string $resourceClass): bool
    {
        return ContentWriteSecurityResourceMetadataCollectionFactory::isContent($resourceClass)
            || is_a($resourceClass, SiteConfigParameter::class, true)
            || $this->publishableStatusChecker->getAttributeReader()->isConfigured($resourceClass);
    }

    private function isOperationAccessible(HttpOperation $operation): bool
    {
        $security = $operation->getSecurity();

        if (null === $security) {
            return true;
        }

        $securityStr = (string) $security;

        if (preg_match('/\bobject\b/', $securityStr)) {
            return true;
        }

        try {
            return $this->authorizationChecker->isGranted(new Expression($securityStr));
        } catch (AuthenticationCredentialsNotFoundException) {
            return false;
        } catch (\Throwable) {
            return true;
        }
    }

    private function getMercureResourceOperation(string $resourceClass): ?HttpOperation
    {
        $resourceMetadataCollection = $this->resourceMetadataCollectionFactory->create($resourceClass);

        try {
            $operation = $resourceMetadataCollection->getOperation(forceCollection: false, httpOperation: true);
        } catch (OperationNotFoundException) {
            return null;
        }

        if (!$operation instanceof HttpOperation) {
            return null;
        }

        $mercure = $operation->getMercure();

        if (!$mercure) {
            return null;
        }

        return $operation;
    }

    private function buildAbsoluteUrl(): string
    {
        $scheme = $this->requestContext->getScheme();
        $host = $this->requestContext->getHost();
        $defaultPort = $this->requestContext->isSecure() ? $this->requestContext->getHttpsPort() : $this->requestContext->getHttpPort();
        if (80 !== $defaultPort && 443 !== $defaultPort) {
            return \sprintf('%s://%s:%d', $scheme, $host, $defaultPort);
        }

        return \sprintf('%s://%s', $scheme, $host);
    }
}
