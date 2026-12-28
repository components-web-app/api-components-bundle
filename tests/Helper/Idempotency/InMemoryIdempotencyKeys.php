<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Helper\Idempotency;

use Cwa\ApiBundle\Helper\Idempotency\IdempotencyKeys;
use Cwa\ApiBundle\Repository\Security\IdempotencyKeyRepository;
use Cwa\ApiBundle\Tests\Security\AttemptCounterDatabase;
use Doctrine\ORM\EntityManager;
use Symfony\Component\Clock\MockClock;

final class InMemoryIdempotencyKeys
{
    /**
     * @return array{IdempotencyKeys, EntityManager, MockClock}
     */
    public static function create(): array
    {
        $entityManager = AttemptCounterDatabase::entityManager(['driver' => 'pdo_sqlite', 'memory' => true]);
        AttemptCounterDatabase::recreateSchema($entityManager, true);
        $clock = new MockClock('2026-12-01 12:00:00', 'UTC');

        return [new IdempotencyKeys(new IdempotencyKeyRepository(AttemptCounterDatabase::registry($entityManager)), $clock, 'secret'), $entityManager, $clock];
    }
}
