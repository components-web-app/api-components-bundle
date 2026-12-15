<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Helper\Sso\Oidc;

use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Silverback\ApiComponentsBundle\Exception\ProviderException;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class OidcDiscovery
{
    public const string PATH = '/.well-known/openid-configuration';
    public const int LIFETIME = 3600;
    public const int FAILURE_LIFETIME = 60;
    public const int TIMEOUT = 10;
    private const string FAILED = 'failed';

    private HttpClientInterface $client;

    public function __construct(
        HttpClientInterface $client,
        private CacheItemPoolInterface $cache,
        private ?LoggerInterface $logger = null,
    ) {
        $this->client = self::withoutRetries($client);
    }

    public static function withoutRetries(HttpClientInterface $client): HttpClientInterface
    {
        try {
            return $client->withOptions(['max_retries' => 0]);
        } catch (\InvalidArgumentException) {
            return $client;
        }
    }

    public static function url(string $issuer): string
    {
        return rtrim($issuer, '/') . self::PATH;
    }

    public function configuration(string $issuer): OidcConfiguration
    {
        $item = $this->cache->getItem('sso_oidc_' . hash('sha256', $issuer));
        $entry = $item->isHit() ? $item->get() : null;
        if (\is_array($entry)) {
            if (true === ($entry[self::FAILED] ?? null)) {
                throw new ProviderException(\sprintf('The discovery document of %s failed to load less than %d seconds ago.', $issuer, self::FAILURE_LIFETIME));
            }
            $configuration = OidcConfiguration::fromDocument($entry, $issuer);
            if (null !== $configuration) {
                return $configuration;
            }
        }
        try {
            $configuration = $this->fetch($issuer);
        } catch (ProviderException $exception) {
            $this->logger?->error('The OpenID Connect discovery of {issuer} failed: {message}', ['issuer' => $issuer, 'message' => $exception->getMessage(), 'exception' => $exception]);
            $item->set([self::FAILED => true]);
            $item->expiresAfter(self::FAILURE_LIFETIME);
            $this->cache->save($item);

            throw $exception;
        }
        $item->set($configuration->toDocument());
        $item->expiresAfter(self::LIFETIME);
        $this->cache->save($item);

        return $configuration;
    }

    private function fetch(string $issuer): OidcConfiguration
    {
        $url = self::url($issuer);
        try {
            $response = $this->client->request('GET', $url, ['headers' => ['Accept' => 'application/json'], 'timeout' => self::TIMEOUT, 'max_duration' => self::TIMEOUT]);
            $document = 200 === $response->getStatusCode() ? $response->toArray(false) : null;
        } catch (ExceptionInterface $exception) {
            throw new ProviderException(\sprintf('%s could not be read.', $url), 0, $exception);
        }

        return (null === $document ? null : OidcConfiguration::fromDocument($document, $issuer))
            ?? throw new ProviderException(\sprintf('%s is not the discovery document of %s.', $url, $issuer));
    }
}
