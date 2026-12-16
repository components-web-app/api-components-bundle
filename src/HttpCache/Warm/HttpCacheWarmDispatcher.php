<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\HttpCache\Warm;

use Psr\Log\LoggerInterface;
use Silverback\ApiComponentsBundle\Message\WarmHttpCacheMessage;
use Symfony\Component\Messenger\Exception\ExceptionInterface;
use Symfony\Component\Messenger\MessageBusInterface;

final readonly class HttpCacheWarmDispatcher
{
    public const array ACCEPT_ENCODINGS = [ModuleRequestHeaders::ACCEPT_ENCODING, 'br'];

    public function __construct(
        private ?MessageBusInterface $messageBus,
        private ?LoggerInterface $logger = null,
        private bool $enabled = true,
    ) {
    }

    public function dispatch(): void
    {
        if (!$this->enabled) {
            return;
        }

        if (null === $this->messageBus) {
            $this->logger?->warning('http_cache.warm_after_purge is enabled but no message bus is configured, so the HTTP cache was not warmed after purging all of it');

            return;
        }

        foreach (self::ACCEPT_ENCODINGS as $acceptEncoding) {
            try {
                $this->messageBus->dispatch(new WarmHttpCacheMessage($acceptEncoding));
            } catch (ExceptionInterface $exception) {
                $this->logger?->error(\sprintf('The HTTP cache warm with Accept-Encoding %s could not be dispatched after purging all of the HTTP cache; the purge itself succeeded: %s', $acceptEncoding, $exception->getMessage()), ['exception' => $exception]);
            }
        }
    }
}
