<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\DataProvider\StateProvider;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Cwa\ApiBundle\ApiResource\IdempotencyKeyOutcome;
use Cwa\ApiBundle\Exception\IdempotencyKeyException;
use Cwa\ApiBundle\Helper\Idempotency\IdempotencyKeys;
use Cwa\ApiBundle\Helper\Publishable\PublishableStatusChecker;

/**
 * @implements ProviderInterface<IdempotencyKeyOutcome>
 */
final readonly class IdempotencyKeyOutcomeStateProvider implements ProviderInterface
{
    public function __construct(
        private IdempotencyKeys $keys,
        private PublishableStatusChecker $publishableStatusChecker,
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): ?IdempotencyKeyOutcome
    {
        try {
            $stored = $this->keys->find(IdempotencyKeys::parse((string) ($uriVariables['key'] ?? '')));
        } catch (IdempotencyKeyException) {
            return null;
        }
        if (null === $stored || null === $stored->resourceClass || !class_exists($stored->resourceClass) || !$this->publishableStatusChecker->isGranted($stored->resourceClass)) {
            return null;
        }

        return new IdempotencyKeyOutcome($stored->key, $stored->status, $stored->method, $stored->path, $stored->responseStatus, $stored->resource, $stored->version, $stored->createdAt, $stored->leaseExpiresAt);
    }
}
