<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\DataProcessor\StateProcessor;

use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Exception\InvalidArgumentException;
use ApiPlatform\Metadata\GraphQl\Mutation;
use ApiPlatform\Metadata\IriConverterInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\State\ProcessorInterface;
use Cwa\ApiBundle\DataProcessor\StateProcessor\IdempotencyKeyStateProcessor;
use Cwa\ApiBundle\Entity\Utility\VersionedInterface;
use Cwa\ApiBundle\Exception\IdempotencyKeyException;
use Cwa\ApiBundle\Helper\Idempotency\IdempotencyKeys;
use Cwa\ApiBundle\Tests\Helper\Idempotency\InMemoryIdempotencyKeys;
use Doctrine\ORM\EntityManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\UuidInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\User\InMemoryUser;

final class IdempotencyKeyStateProcessorTest extends TestCase
{
    private const string KEY = '6f1c2d3e-4b5a-4c6d-8e7f-9a0b1c2d3e4f';

    private IdempotencyKeys $keys;
    private EntityManager $entityManager;
    private MockClock $clock;
    private int $writes = 0;
    private ?bool $writtenInTransaction = null;

    protected function setUp(): void
    {
        [$this->keys, $this->entityManager, $this->clock] = InMemoryIdempotencyKeys::create();
    }

    /**
     * @return iterable<string, array{Operation, int}>
     */
    public static function statuses(): iterable
    {
        yield 'a PATCH' => [new Patch(), 200];
        yield 'a POST' => [new Post(), 201];
        yield 'an operation status' => [new Patch(status: 202), 202];
    }

    #[DataProvider('statuses')]
    public function test_the_write_and_its_outcome_are_one_transaction(Operation $operation, int $status): void
    {
        $request = $this->reservedRequest();
        $written = self::versioned(7);

        self::assertSame($written, $this->processor($written)->process(new \stdClass(), $operation, [], ['request' => $request]));

        self::assertSame([1, true], [$this->writes, $this->writtenInTransaction]);
        self::assertSame(['completed', $status, '/written', 7], self::outcome($this->keys));
        self::assertTrue($request->attributes->get(IdempotencyKeys::REQUEST_ATTRIBUTE)->completed);
    }

    public function test_a_delete_records_the_iri_of_what_it_deleted_and_no_version(): void
    {
        $this->processor(null)->process(self::versioned(3), new Delete(), [], ['request' => $this->reservedRequest()]);

        self::assertSame(['completed', 204, '/before', null], self::outcome($this->keys));
    }

    public function test_a_result_that_is_not_a_resource_or_has_no_iri_records_none(): void
    {
        $iriConverter = $this->createStub(IriConverterInterface::class);
        $iriConverter->method('getIriFromResource')->willThrowException(new InvalidArgumentException('no IRI'));
        $processor = new IdempotencyKeyStateProcessor($this->inner(new \stdClass()), $this->keys, $iriConverter);
        $processor->process(new \stdClass(), new Patch(), [], ['request' => $this->reservedRequest()]);
        $other = '0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d';
        $this->processor('not an object')->process(new \stdClass(), new Patch(), [], ['request' => $this->reservedRequest($other)]);

        self::assertSame(['completed', 200, null, null], self::outcome($this->keys));
        self::assertSame(['completed', 200, null, null], self::outcome($this->keys, $other));
    }

    public function test_a_write_whose_lease_ran_out_is_rolled_back_and_refused(): void
    {
        $request = $this->reservedRequest();
        $this->clock->modify('+60 seconds');
        $table = $this->entityManager->getClassMetadata(\Cwa\ApiBundle\Entity\Security\AttemptCount::class)->getTableName();
        $inner = new class($this->entityManager, $table) implements ProcessorInterface {
            public function __construct(private EntityManager $entityManager, private string $table)
            {
            }

            public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
            {
                $this->entityManager->getConnection()->insert($this->table, ['attempt_key' => 'written', 'attempt_count' => 1, 'window_start' => '2026-12-01 12:00:00']);

                return $data;
            }
        };

        try {
            (new IdempotencyKeyStateProcessor($inner, $this->keys, $this->createStub(IriConverterInterface::class)))->process(new \stdClass(), new Patch(), [], ['request' => $request]);
            self::fail('No refusal was thrown.');
        } catch (IdempotencyKeyException $exception) {
            self::assertSame(IdempotencyKeyException::LEASE_LOST, $exception->reason);
        }

        self::assertSame(0, (int) $this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM ' . $table));
        self::assertFalse($request->attributes->get(IdempotencyKeys::REQUEST_ATTRIBUTE)->completed);
    }

    /**
     * @return iterable<string, array{\Closure(self): array{Operation, array<string, mixed>}}>
     */
    public static function passedThrough(): iterable
    {
        yield 'no request' => [static fn (self $test): array => [new Patch(), []]];
        yield 'no reservation' => [static fn (self $test): array => [new Patch(), ['request' => Request::create('/x', 'PATCH')]]];
        yield 'a completed reservation' => [static function (self $test): array {
            $request = $test->reservedRequest();
            $request->attributes->get(IdempotencyKeys::REQUEST_ATTRIBUTE)->markCompleted(1);

            return [new Patch(), ['request' => $request]];
        }];
        yield 'not an HTTP operation' => [static fn (self $test): array => [new Mutation(), ['request' => $test->reservedRequest()]]];
    }

    /**
     * @param \Closure(self): array{Operation, array<string, mixed>} $arrange
     */
    #[DataProvider('passedThrough')]
    public function test_anything_else_is_written_as_it_is_and_records_nothing(\Closure $arrange): void
    {
        [$operation, $context] = $arrange($this);

        $this->processor(self::versioned(2))->process(new \stdClass(), $operation, [], $context);

        self::assertSame([1, false], [$this->writes, $this->writtenInTransaction]);
        self::assertNotSame('completed', $this->keys->find(self::KEY)?->status);
    }

    public function reservedRequest(string $key = self::KEY): Request
    {
        $request = Request::create('/x', 'PATCH', content: '{}');
        $request->attributes->set(IdempotencyKeys::REQUEST_ATTRIBUTE, $this->keys->reserve($key, new InMemoryUser('alice', null), $request, null));

        return $request;
    }

    /**
     * @return list<mixed>
     */
    private static function outcome(IdempotencyKeys $keys, string $key = self::KEY): array
    {
        $stored = $keys->find($key);

        return [$stored?->status, $stored?->responseStatus, $stored?->resource, $stored?->version];
    }

    private function processor(mixed $written): IdempotencyKeyStateProcessor
    {
        $iriConverter = $this->createStub(IriConverterInterface::class);
        $iriConverter->method('getIriFromResource')->willReturnCallback(static fn (object $resource): string => $resource === $written ? '/written' : '/before');

        return new IdempotencyKeyStateProcessor($this->inner($written), $this->keys, $iriConverter);
    }

    private function inner(mixed $written): ProcessorInterface
    {
        return new class($this, $written) implements ProcessorInterface {
            public function __construct(private IdempotencyKeyStateProcessorTest $test, private mixed $written)
            {
            }

            public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
            {
                $this->test->recordWrite();

                return $this->written;
            }
        };
    }

    public function recordWrite(): void
    {
        ++$this->writes;
        $this->writtenInTransaction = $this->entityManager->getConnection()->isTransactionActive();
    }

    private static function versioned(int $version): VersionedInterface
    {
        return new class($version) implements VersionedInterface {
            public function __construct(private int $version)
            {
            }

            public function getId(): ?UuidInterface
            {
                return null;
            }

            public function getResourceVersion(): int
            {
                return $this->version;
            }
        };
    }
}
