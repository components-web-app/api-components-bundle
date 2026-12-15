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
use ApiPlatform\Metadata\Exception\RuntimeException;
use Doctrine\ORM\PersistentCollection;
use Psr\Log\LoggerInterface;
use Silverback\ApiComponentsBundle\DataCollector\CwaCollectorData;
use Silverback\ApiComponentsBundle\Exception\HttpCachePurgeFailedException;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientExceptionInterface;

class HttpCachePurger implements ResourceChangedPropagatorInterface
{
    public const string RENDERED_HTML_TAG = 'cwa-html';

    /** @var array<string, string> */
    private array $tags;
    private bool $purgeRenderedHtml;

    public function __construct(
        private readonly HttpCacheTags $httpCacheTags,
        private readonly ?PurgerInterface $httpCachePurger,
        private readonly ?CwaCollectorData $collectorData = null,
        private readonly ?LoggerInterface $logger = null,
    ) {
        $this->reset();
    }

    public function add(object $item, ?string $type = null): void
    {
        if (!is_iterable($item)) {
            $this->collectResource($item);

            return;
        }

        if ($item instanceof PersistentCollection) {
            $item = clone $item;
        }

        foreach ($item as $i) {
            $this->collectResource($i);
        }
    }

    public function collectResource(?object $entity): void
    {
        if (null === $entity) {
            return;
        }

        $this->purgeRenderedHtml = $this->purgeRenderedHtml || $this->httpCacheTags->rendersHtml($entity);
        $this->addTags($this->httpCacheTags->ofResource($entity));
    }

    /**
     * @param list<string> $tags
     */
    public function addTags(array $tags): void
    {
        foreach ($tags as $tag) {
            $this->tags[$tag] = $tag;
        }
    }

    public function propagate(): void
    {
        $iris = array_values($this->tags);
        if ($this->purgeRenderedHtml) {
            $iris[] = self::RENDERED_HTML_TAG;
        }

        if (empty($iris)) {
            return;
        }

        try {
            $this->send($iris);
        } catch (HttpCachePurgeFailedException $exception) {
            $this->logger?->error(\sprintf('The HTTP cache purge after a write failed, so these tags may still be cached; the write itself was saved: %s', $exception->getMessage()), [
                'tags' => $iris,
                'exception' => $exception->getPrevious(),
            ]);
        } finally {
            $this->reset();
        }
    }

    public function purgeRenderedHtml(): void
    {
        $this->send([self::RENDERED_HTML_TAG]);
    }

    public function canPurgeTags(): bool
    {
        return null !== $this->httpCachePurger;
    }

    /**
     * @param list<string> $tags
     */
    public function purgeTags(array $tags): void
    {
        $this->send($tags);
    }

    /**
     * @return list<string>
     */
    public function getResourceTags(object $resource): array
    {
        return $this->httpCacheTags->ofResource($resource);
    }

    public function getRouteTag(string $path): string
    {
        return $this->httpCacheTags->ofRoutePath($path);
    }

    private function send(array $iris): void
    {
        $this->collectorData?->recordCachePurge($iris);
        if (null === $this->httpCachePurger) {
            return;
        }

        try {
            $this->httpCachePurger->purge($iris);
        } catch (HttpClientExceptionInterface|RuntimeException $exception) {
            throw new HttpCachePurgeFailedException(\sprintf('Failed to purge the HTTP cache tags "%s": %s', implode('", "', $iris), $exception->getMessage()), previous: $exception);
        }
    }

    public function reset(): void
    {
        $this->tags = [];
        $this->purgeRenderedHtml = false;
    }
}
