<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Helper\Sso\IdToken;

use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Silverback\ApiComponentsBundle\Exception\ProviderException;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class JwksProvider
{
    public const string POOL = 'silverback.api_components.sso.jwks_cache';
    public const int LIFETIME = 3600;
    public const int REFETCH_INTERVAL = 300;
    public const int TIMEOUT = 10;

    public function __construct(
        private HttpClientInterface $client,
        private CacheItemPoolInterface $cache,
        private ClockInterface $clock,
    ) {
    }

    public function key(string $uri, string $kid): ?string
    {
        $item = $this->cache->getItem('sso_jwks_' . hash('sha256', $uri));
        $entry = $item->isHit() ? $item->get() : null;
        $now = $this->clock->now()->getTimestamp();
        if (!\is_array($entry) || !\is_int($entry['fetchedAt'] ?? null) || !\is_array($entry['keys'] ?? null) || $now - $entry['fetchedAt'] >= self::LIFETIME) {
            $entry = $this->fetch($uri, $item, $now);
        } elseif (!isset($entry['keys'][$kid]) && $now - $entry['fetchedAt'] >= self::REFETCH_INTERVAL) {
            $entry = $this->fetch($uri, $item, $now);
        }
        $key = $entry['keys'][$kid] ?? null;

        return \is_string($key) ? $key : null;
    }

    /**
     * @return array{fetchedAt: int, keys: array<string, string>}
     */
    private function fetch(string $uri, CacheItemInterface $item, int $now): array
    {
        try {
            $response = $this->client->request('GET', $uri, ['headers' => ['Accept' => 'application/json'], 'timeout' => self::TIMEOUT, 'max_duration' => self::TIMEOUT]);
            $body = 200 === $response->getStatusCode() ? $response->toArray(false) : null;
        } catch (ExceptionInterface $exception) {
            throw new ProviderException(\sprintf('The signing keys at %s could not be read.', $uri), 0, $exception);
        }
        if (!\is_array($body) || !\is_array($body['keys'] ?? null)) {
            throw new ProviderException(\sprintf('The signing keys at %s could not be read.', $uri));
        }
        $keys = [];
        foreach ($body['keys'] as $jwk) {
            $pem = RsaPublicKey::fromJwk($jwk);
            if (null !== $pem && \is_array($jwk) && \is_string($jwk['kid'] ?? null)) {
                $keys[$jwk['kid']] = $pem;
            }
        }
        $entry = ['fetchedAt' => $now, 'keys' => $keys];
        $item->set($entry);
        $item->expiresAfter(self::LIFETIME);
        $this->cache->save($item);

        return $entry;
    }
}
