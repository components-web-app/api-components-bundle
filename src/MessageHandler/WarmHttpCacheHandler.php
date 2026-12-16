<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\MessageHandler;

use Psr\Log\LoggerInterface;
use Silverback\ApiComponentsBundle\HttpCache\Warm\HttpCacheWarmer;
use Silverback\ApiComponentsBundle\HttpCache\Warm\HttpCacheWarmResult;
use Silverback\ApiComponentsBundle\HttpCache\Warm\PublicRoutePaths;
use Silverback\ApiComponentsBundle\Message\WarmHttpCacheMessage;

final readonly class WarmHttpCacheHandler
{
    public function __construct(
        private PublicRoutePaths $publicRoutePaths,
        private HttpCacheWarmer $httpCacheWarmer,
        private string $baseUrl = 'http://localhost',
        private int $concurrency = 2,
        private float $maxTime = 60.0,
        private float $timeout = 30.0,
        private ?int $limit = null,
        private ?int $requestsPerConnection = null,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public static function isBaseUrl(string $value): bool
    {
        return 1 === preg_match('{\Ahttps?://[^/]}i', $value);
    }

    public function __invoke(WarmHttpCacheMessage $message): ?HttpCacheWarmResult
    {
        $invalidOptions = $this->findInvalidOptions();
        if ([] !== $invalidOptions) {
            $this->logger?->error(\sprintf('The HTTP cache was not warmed after purging all of it: http_cache.warm_after_purge has an invalid value for %s', implode(', ', $invalidOptions)));

            return null;
        }

        if (!$this->httpCacheWarmer->canDecode($message->acceptEncoding)) {
            $this->logger?->error(\sprintf('The HTTP cache was not warmed with Accept-Encoding %s after purging all of it: the brotli PHP extension is not installed, so the warm could not follow a route to its manifest and components', $message->acceptEncoding));

            return null;
        }

        $paths = $this->publicRoutePaths->find($this->limit);
        if ([] === $paths) {
            $this->logger?->info('There is no public route to warm after purging all of the HTTP cache');

            return null;
        }

        $result = $this->httpCacheWarmer->warm($paths, $this->baseUrl, $this->concurrency, $this->maxTime, $this->timeout, $message->acceptEncoding, $this->requestsPerConnection);

        $this->logger?->info(\sprintf(
            'Warmed %d %s after purging all of the HTTP cache with Accept-Encoding %s: %d requests, %d hits, %d misses, %d failed%s',
            \count($paths),
            1 === \count($paths) ? 'route' : 'routes',
            $message->acceptEncoding,
            $result->countRequests(),
            $result->countHits(),
            $result->countMisses(),
            $result->countFailed(),
            $result->isStopped() ? \sprintf('; stopped after the maximum time of %s seconds, before every route was warmed', $this->maxTime) : '',
        ));

        return $result;
    }

    /**
     * @return list<string>
     */
    private function findInvalidOptions(): array
    {
        return array_keys(array_filter([
            'base_url' => !self::isBaseUrl($this->baseUrl),
            'max_time' => $this->maxTime <= 0,
            'concurrency' => $this->concurrency < 1,
            'timeout' => $this->timeout <= 0,
            'limit' => null !== $this->limit && $this->limit < 1,
            'requests_per_connection' => null !== $this->requestsPerConnection && $this->requestsPerConnection < 1,
        ]));
    }
}
