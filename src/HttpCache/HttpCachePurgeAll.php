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

use ApiPlatform\HttpCache\PurgerInterface;
use ApiPlatform\HttpCache\SouinPurger;
use Silverback\ApiComponentsBundle\Exception\HttpCachePurgeAllFailedException;
use Silverback\ApiComponentsBundle\HttpCache\Warm\HttpCacheWarmDispatcher;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * @internal
 */
class HttpCachePurgeAll
{
    /**
     * @param list<array{url: string, client: HttpClientInterface}> $invalidationClients
     */
    public function __construct(
        private readonly ?PurgerInterface $purger,
        private readonly array $invalidationClients = [],
        private readonly ?HttpCacheWarmDispatcher $warmDispatcher = null,
    ) {
    }

    public function canPurgeAll(): bool
    {
        return $this->purger instanceof SouinPurger && [] !== $this->invalidationClients;
    }

    public function purgeAll(): void
    {
        if (!$this->canPurgeAll()) {
            return;
        }

        foreach ($this->invalidationClients as ['url' => $url, 'client' => $client]) {
            $souinFlushUrl = rtrim($url, '/') . '/flush';
            try {
                $statusCode = $client->request('PURGE', $souinFlushUrl)->getStatusCode();
            } catch (ExceptionInterface $exception) {
                throw new HttpCachePurgeAllFailedException(\sprintf('Failed to purge all of the HTTP cache at %s: %s', $souinFlushUrl, $exception->getMessage()), previous: $exception);
            }
            if ($statusCode < 200 || $statusCode >= 300) {
                throw new HttpCachePurgeAllFailedException(\sprintf('Failed to purge all of the HTTP cache at %s: the cache responded with %d', $souinFlushUrl, $statusCode));
            }
        }

        $this->warmDispatcher?->dispatch();
    }
}
