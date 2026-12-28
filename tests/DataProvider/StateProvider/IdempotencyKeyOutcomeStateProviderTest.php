<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\DataProvider\StateProvider;

use ApiPlatform\Metadata\Get;
use Cwa\ApiBundle\ApiResource\IdempotencyKeyOutcome;
use Cwa\ApiBundle\AttributeReader\PublishableAttributeReader;
use Cwa\ApiBundle\DataProvider\StateProvider\IdempotencyKeyOutcomeStateProvider;
use Cwa\ApiBundle\Helper\Idempotency\IdempotencyKeys;
use Cwa\ApiBundle\Helper\Publishable\PublishableStatusChecker;
use Cwa\ApiBundle\Tests\Helper\Idempotency\InMemoryIdempotencyKeys;
use Cwa\ApiBundle\Tests\Security\AttemptCounterDatabase;
use Doctrine\ORM\EntityManager;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;

final class IdempotencyKeyOutcomeStateProviderTest extends TestCase
{
    private const string KEY = '6f1c2d3e-4b5a-4c6d-8e7f-9a0b1c2d3e4f';

    private IdempotencyKeys $keys;
    private EntityManager $entityManager;

    protected function setUp(): void
    {
        [$this->keys, $this->entityManager] = InMemoryIdempotencyKeys::create();
    }

    public function test_a_caller_granted_the_draft_permission_of_the_class_written_gets_its_outcome(): void
    {
        $this->keys->complete($this->keys->reserve(self::KEY, new InMemoryUser('alice', null), Request::create('/component/x', 'PATCH'), \stdClass::class), 200, '/component/x', 4);

        $outcome = $this->provider(true)->provide(new Get(), ['key' => Uuid::fromString(strtoupper(self::KEY))]);

        self::assertInstanceOf(IdempotencyKeyOutcome::class, $outcome);
        self::assertSame([self::KEY, 'completed', 'PATCH', '/component/x', 200, '/component/x', 4, '2026-12-01T12:00:00+00:00', null], [$outcome->key, $outcome->status, $outcome->method, $outcome->path, $outcome->responseStatus, $outcome->resource, $outcome->version, $outcome->createdAt->format(\DATE_ATOM), $outcome->leaseExpiresAt]);
    }

    public function test_an_outcome_in_progress_carries_its_lease(): void
    {
        $this->keys->reserve(self::KEY, new InMemoryUser('alice', null), Request::create('/component/x', 'PATCH'), \stdClass::class);

        self::assertSame('2026-12-01T12:01:00+00:00', $this->provider(true)->provide(new Get(), ['key' => self::KEY])?->leaseExpiresAt?->format(\DATE_ATOM));
    }

    public function test_nothing_is_found_for_an_unknown_or_invalid_key_a_key_with_no_class_or_a_caller_not_granted(): void
    {
        $this->keys->reserve(self::KEY, new InMemoryUser('alice', null), Request::create('/x', 'PATCH'), \stdClass::class);
        $noClass = '0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d';
        $this->keys->reserve($noClass, new InMemoryUser('alice', null), Request::create('/x', 'PATCH'), null);
        $gone = '1a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d';
        $this->keys->reserve($gone, new InMemoryUser('alice', null), Request::create('/x', 'PATCH'), 'App\\Entity\\Removed');

        self::assertNull($this->provider(false)->provide(new Get(), ['key' => self::KEY]));
        self::assertNull($this->provider(true)->provide(new Get(), ['key' => $noClass]));
        self::assertNull($this->provider(true)->provide(new Get(), ['key' => $gone]));
        self::assertNull($this->provider(true)->provide(new Get(), ['key' => '2a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d']));
        self::assertNull($this->provider(true)->provide(new Get(), ['key' => 'not-a-key']));
        self::assertNull($this->provider(true)->provide(new Get(), []));
    }

    private function provider(bool $granted): IdempotencyKeyOutcomeStateProvider
    {
        $registry = AttemptCounterDatabase::registry($this->entityManager);
        $authorizationChecker = $this->createStub(AuthorizationCheckerInterface::class);
        $authorizationChecker->method('isGranted')->willReturn($granted);

        return new IdempotencyKeyOutcomeStateProvider($this->keys, new PublishableStatusChecker($registry, new PublishableAttributeReader($registry), $authorizationChecker, "is_granted('ROLE_CMS_EDITOR')"));
    }
}
