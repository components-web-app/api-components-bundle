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

use Cwa\ApiBundle\Entity\User\AbstractUser;
use Cwa\ApiBundle\Exception\IdempotencyKeyException;
use Cwa\ApiBundle\Exception\IdempotentReplayException;
use Cwa\ApiBundle\Helper\Idempotency\IdempotencyKeys;
use Cwa\ApiBundle\Helper\Idempotency\IdempotencyReservation;
use Cwa\ApiBundle\Helper\Idempotency\StoredIdempotencyKey;
use Cwa\ApiBundle\Repository\Security\IdempotencyKeyRepository;
use Cwa\ApiBundle\Tests\Doctrine\Extension\ORM\RouteDatabaseTrait;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Doctrine\QueryCountingMiddleware;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\User;
use Cwa\ApiBundle\Tests\Security\AttemptCounterDatabase;
use Doctrine\ORM\EntityManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Core\User\UserInterface;

#[CoversClass(IdempotencyKeys::class)]
#[CoversClass(IdempotencyKeyRepository::class)]
#[CoversClass(IdempotencyReservation::class)]
#[CoversClass(StoredIdempotencyKey::class)]
#[CoversClass(IdempotencyKeyException::class)]
#[CoversClass(IdempotentReplayException::class)]
final class IdempotencyKeysTest extends TestCase
{
    use RouteDatabaseTrait;

    private const string KEY = '6f1c2d3e-4b5a-4c6d-8e7f-9a0b1c2d3e4f';

    /** @var array<string, mixed> */
    private array $parameters;
    private ?string $file = null;
    private MockClock $clock;
    private EntityManager $entityManager;

    protected function setUp(): void
    {
        $this->parameters = self::connectionParameters();
        if ($this->parameters['memory'] ?? false) {
            $this->file = (string) tempnam(sys_get_temp_dir(), 'idempotency-keys-');
            $this->parameters = ['driver' => 'pdo_sqlite', 'path' => $this->file];
        }
        $this->clock = new MockClock('2026-12-01 12:00:00', 'Europe/London');
        $this->entityManager = AttemptCounterDatabase::entityManager($this->parameters);
        AttemptCounterDatabase::recreateSchema($this->entityManager, false);
    }

    protected function tearDown(): void
    {
        $this->entityManager->getConnection()->close();
        if (null !== $this->file) {
            unlink($this->file);
        }
    }

    public function test_a_reservation_is_stored_in_progress_with_a_lease_and_completing_it_stores_the_outcome(): void
    {
        $keys = $this->keys();
        $reservation = $keys->reserve(self::KEY, self::alice(), self::request(), \stdClass::class);
        $inProgress = $keys->find(self::KEY);
        $before = [$reservation->key, \strlen($reservation->leaseToken), $reservation->completed, $reservation->version];

        self::assertTrue($keys->complete($reservation, 200, '/component/x', 4));

        self::assertSame([self::KEY, 32, false, null], $before);
        self::assertNotNull($inProgress);
        self::assertSame(['in_progress', $reservation->leaseToken, '2026-12-01T12:01:00+00:00', '2026-12-01T12:00:00+00:00', 'PATCH', '/component/x', \stdClass::class, null, null, null, false], [$inProgress->status, $inProgress->leaseToken, $inProgress->leaseExpiresAt?->format(\DATE_ATOM), $inProgress->createdAt->format(\DATE_ATOM), $inProgress->method, $inProgress->path, $inProgress->resourceClass, $inProgress->responseStatus, $inProgress->resource, $inProgress->version, $inProgress->isCompleted()]);
        $completed = $keys->find(self::KEY);
        self::assertNotNull($completed);
        self::assertSame(['completed', null, null, 200, '/component/x', 4, true], [$completed->status, $completed->leaseToken, $completed->leaseExpiresAt, $completed->responseStatus, $completed->resource, $completed->version, $completed->isCompleted()]);
        self::assertSame([true, 4], [$reservation->completed, $reservation->version]);
    }

    public function test_an_outcome_with_no_resource_or_version_is_stored_as_null(): void
    {
        $keys = $this->keys();
        $keys->complete($keys->reserve(self::KEY, self::alice(), self::request('DELETE'), null), 204, null, null);

        $stored = $keys->find(self::KEY);

        self::assertNotNull($stored);
        self::assertSame([204, null, null, null], [$stored->responseStatus, $stored->resource, $stored->version, $stored->resourceClass]);
    }

    public function test_a_repeat_of_a_completed_request_is_a_replay_of_its_outcome(): void
    {
        $keys = $this->keys();
        $reservation = $keys->reserve(self::KEY, self::alice(), self::request(), null);
        $keys->complete($reservation, 200, '/component/x', 4);
        $keys->recordResponse($reservation, new Response('{}', 200));

        try {
            $keys->reserve(self::KEY, self::alice(), self::request(), null);
            self::fail('No replay was thrown.');
        } catch (IdempotentReplayException $exception) {
            self::assertSame([200, '/component/x', 4], [$exception->first->responseStatus, $exception->first->resource, $exception->first->version]);
        }
    }

    public function test_a_completed_key_whose_response_is_not_recorded_yet_is_in_progress_for_a_second(): void
    {
        $keys = $this->keys();
        $keys->complete($keys->reserve(self::KEY, self::alice(), self::request(), null), 200, '/component/x', 4);

        $refusal = $this->refusal(static fn () => $keys->reserve(self::KEY, self::alice(), self::request(), null));

        self::assertSame([IdempotencyKeyException::IN_PROGRESS, 409, ['status' => 'in_progress'], ['Retry-After' => '1']], [$refusal->reason, $refusal->getStatusCode(), $refusal->first, $refusal->getHeaders()]);
    }

    public function test_a_completed_key_whose_response_was_never_recorded_is_replayed_from_its_resource_once_its_lease_would_have_ended(): void
    {
        $keys = $this->keys();
        $keys->complete($keys->reserve(self::KEY, self::alice(), self::request(), null), 200, '/component/x', 4);
        $this->clock->modify('+59 seconds');
        $pending = $this->refusal(static fn () => $keys->reserve(self::KEY, self::alice(), self::request(), null));
        $this->clock->modify('+1 second');

        try {
            $keys->reserve(self::KEY, self::alice(), self::request(), null);
            self::fail('No replay was thrown.');
        } catch (IdempotentReplayException $exception) {
            self::assertSame([IdempotencyKeyException::IN_PROGRESS, 200, '/component/x', 4, null], [$pending->reason, $exception->first->responseStatus, $exception->first->resource, $exception->first->version, $exception->first->responseBody]);
        }
    }

    public function test_the_first_response_is_recorded_once_with_its_status_body_and_only_the_headers_that_describe_it(): void
    {
        $keys = $this->keys();
        $reservation = $keys->reserve(self::KEY, self::alice(), self::request(), null);
        $keys->complete($reservation, 201, '/component/x', 4);
        $this->clock->modify('+2 seconds');

        $recorded = $keys->recordResponse($reservation, new Response('{"status":"failed"}', 502, ['Content-Type' => 'application/problem+json', 'Content-Language' => 'en', 'Content-Location' => '/payments/1', 'Location' => '/payments/1', 'ETag' => '"4"', 'Link' => '</hub>; rel="mercure"', 'Set-Cookie' => 'a=b', 'Cache-Control' => 'public', 'X-Other' => 'x']));
        $again = $keys->recordResponse($reservation, new Response('{"other":true}', 200));

        $stored = $keys->find(self::KEY);
        self::assertNotNull($stored);
        self::assertSame([true, false], [$recorded, $again]);
        self::assertSame([502, '{"status":"failed"}', '2026-12-01T12:00:02+00:00', true], [$stored->responseStatus, $stored->responseBody, $stored->respondedAt?->format(\DATE_ATOM), $stored->isResponded()]);
        $headers = $stored->responseHeaders ?? [];
        ksort($headers);
        self::assertSame(['Content-Language' => ['en'], 'Content-Location' => ['/payments/1'], 'Content-Type' => ['application/problem+json'], 'ETag' => ['"4"'], 'Link' => ['</hub>; rel="mercure"'], 'Location' => ['/payments/1']], $headers);
    }

    public function test_a_response_body_that_is_streamed_or_too_large_is_recorded_without_it(): void
    {
        $keys = $this->keys();
        $streamed = $keys->reserve(self::KEY, self::alice(), self::request(), null);
        $keys->complete($streamed, 200, '/component/x', 4);
        $large = $keys->reserve('0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d', self::alice(), self::request(), null);
        $keys->complete($large, 200, '/component/x', 4);

        $keys->recordResponse($streamed, new StreamedResponse(static function (): void {}, 200, ['Content-Type' => 'text/plain']));
        $keys->recordResponse($large, new Response(str_repeat('a', IdempotencyKeys::MAX_RESPONSE_BODY_BYTES + 1), 200));

        foreach ([self::KEY, '0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d'] as $key) {
            $stored = $keys->find($key);
            self::assertNotNull($stored);
            self::assertSame([200, null, true], [$stored->responseStatus, $stored->responseBody, $stored->isResponded()]);
        }
    }

    public function test_a_body_of_exactly_the_largest_size_is_recorded(): void
    {
        $keys = $this->keys();
        $reservation = $keys->reserve(self::KEY, self::alice(), self::request(), null);
        $keys->complete($reservation, 200, '/component/x', 4);

        $keys->recordResponse($reservation, new Response(str_repeat('a', IdempotencyKeys::MAX_RESPONSE_BODY_BYTES), 200));

        self::assertSame(IdempotencyKeys::MAX_RESPONSE_BODY_BYTES, \strlen((string) $keys->find(self::KEY)?->responseBody));
    }

    public function test_a_request_that_lost_its_lease_never_records_its_response_over_the_winner(): void
    {
        $keys = $this->keys();
        $loser = $keys->reserve(self::KEY, self::alice(), self::request(), null);
        $this->clock->modify('+61 seconds');
        $winner = $keys->reserve(self::KEY, self::alice(), self::request(), null);
        $keys->complete($winner, 200, '/component/x', 4);

        self::assertFalse($keys->recordResponse($loser, new Response('{"lost":true}', 409)));
        self::assertTrue($keys->recordResponse($winner, new Response('{"won":true}', 200)));
        self::assertSame([200, '{"won":true}'], [$keys->find(self::KEY)?->responseStatus, $keys->find(self::KEY)?->responseBody]);
    }

    public function test_a_response_is_never_recorded_for_a_reservation_that_did_not_complete(): void
    {
        $keys = $this->keys();
        $reservation = $keys->reserve(self::KEY, self::alice(), self::request(), null);

        self::assertFalse($keys->recordResponse($reservation, new Response('{}', 200)));
        self::assertSame(['in_progress', null, false], [$keys->find(self::KEY)?->status, $keys->find(self::KEY)?->responseStatus, $keys->find(self::KEY)?->isResponded()]);
    }

    /**
     * @return iterable<string, array{Request}>
     */
    public static function otherRequests(): iterable
    {
        yield 'another body' => [self::request('PATCH', '/component/x', '{"html":"other"}')];
        yield 'another method' => [self::request('PUT')];
        yield 'another path' => [self::request('PATCH', '/component/y')];
        yield 'another query string' => [self::request('PATCH', '/component/x?published=true')];
    }

    #[DataProvider('otherRequests')]
    public function test_a_completed_key_sent_with_another_request_is_refused_with_the_first_outcome(Request $other): void
    {
        $keys = $this->keys();
        $keys->complete($keys->reserve(self::KEY, self::alice(), self::request(), null), 200, '/component/x', 4);

        $exception = $this->refusal(static fn () => $keys->reserve(self::KEY, self::alice(), $other, null));

        self::assertSame([IdempotencyKeyException::REUSED, 422, ['status' => 'completed', 'responseStatus' => 200, 'resource' => '/component/x', 'version' => 4], []], [$exception->reason, $exception->getStatusCode(), $exception->first, $exception->getHeaders()]);
    }

    public function test_a_key_still_in_progress_sent_with_another_request_is_refused_without_an_outcome(): void
    {
        $keys = $this->keys();
        $keys->reserve(self::KEY, self::alice(), self::request(), null);

        $exception = $this->refusal(static fn () => $keys->reserve(self::KEY, self::alice(), self::request('PATCH', '/component/x', '{}'), null));

        self::assertSame([IdempotencyKeyException::REUSED, ['status' => 'in_progress']], [$exception->reason, $exception->first]);
    }

    public function test_a_repeat_while_the_first_holds_its_lease_is_in_progress_until_the_lease_ends(): void
    {
        $keys = $this->keys();
        $keys->reserve(self::KEY, self::alice(), self::request(), null);
        $this->clock->modify('+45 seconds');

        $exception = $this->refusal(static fn () => $keys->reserve(self::KEY, self::alice(), self::request(), null));

        self::assertSame([IdempotencyKeyException::IN_PROGRESS, 409, ['Retry-After' => '15'], ['status' => 'in_progress']], [$exception->reason, $exception->getStatusCode(), $exception->getHeaders(), $exception->first]);
    }

    public function test_the_in_progress_refusal_asks_for_at_least_a_second(): void
    {
        self::assertSame(['Retry-After' => '1'], IdempotencyKeyException::inProgress(0)->getHeaders());
    }

    public function test_a_key_another_user_made_is_refused_with_only_its_status(): void
    {
        $keys = $this->keys();
        $keys->complete($keys->reserve(self::KEY, self::alice(), self::request(), null), 200, '/component/x', 4);

        foreach ([new InMemoryUser('bob', null), self::user('0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d')] as $other) {
            $exception = $this->refusal(static fn () => $keys->reserve(self::KEY, $other, self::request(), null));
            self::assertSame([IdempotencyKeyException::OTHER_USER, 422, ['status' => 'completed']], [$exception->reason, $exception->getStatusCode(), $exception->first]);
        }
    }

    public function test_a_stored_user_is_the_same_owner_whatever_its_username_and_case_of_id(): void
    {
        $keys = $this->keys();
        $reservation = $keys->reserve(self::KEY, self::user('0A1B2C3D-4E5F-4A6B-8C7D-9E0F1A2B3C4D', 'before'), self::request(), null);
        $keys->complete($reservation, 200, '/component/x', 4);
        $keys->recordResponse($reservation, new Response('{}', 200));

        $this->expectException(IdempotentReplayException::class);

        $keys->reserve(self::KEY, self::user('0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d', 'after'), self::request(), null);
    }

    public function test_a_lease_that_ran_out_is_taken_over_and_the_first_request_can_no_longer_complete(): void
    {
        $keys = $this->keys();
        $first = $keys->reserve(self::KEY, self::alice(), self::request(), \stdClass::class);
        $this->clock->modify('+60 seconds');

        $second = $keys->reserve(self::KEY, self::alice(), self::request('PATCH', '/component/x', '{"html":"retry"}'), null);

        self::assertNotSame($first->leaseToken, $second->leaseToken);
        self::assertFalse($keys->complete($first, 200, '/component/x', 4));
        self::assertFalse($first->completed);
        $stored = $keys->find(self::KEY);
        self::assertNotNull($stored);
        self::assertSame([$second->leaseToken, '2026-12-01T12:02:00+00:00', '2026-12-01T12:01:00+00:00', null], [$stored->leaseToken, $stored->leaseExpiresAt?->format(\DATE_ATOM), $stored->createdAt->format(\DATE_ATOM), $stored->resourceClass]);
        self::assertTrue($keys->complete($second, 200, '/component/x', 5));
    }

    public function test_a_reservation_can_not_complete_once_its_lease_has_run_out(): void
    {
        $keys = $this->keys();
        $reservation = $keys->reserve(self::KEY, self::alice(), self::request(), null);
        $this->clock->modify('+59 seconds');
        $inTime = $keys->reserve('0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d', self::alice(), self::request(), null);
        $this->clock->modify('+1 second');

        self::assertFalse($keys->complete($reservation, 200, null, null));
        self::assertTrue($keys->complete($inTime, 200, null, null));
    }

    public function test_releasing_deletes_an_uncompleted_reservation_so_the_key_is_free(): void
    {
        $keys = $this->keys();
        $keys->release($keys->reserve(self::KEY, self::alice(), self::request(), null));

        self::assertNull($keys->find(self::KEY));
        $keys->reserve(self::KEY, new InMemoryUser('bob', null), self::request('POST'), null);
        self::assertSame('POST', $keys->find(self::KEY)?->method);
    }

    public function test_releasing_leaves_a_completed_key_and_a_reservation_taken_over(): void
    {
        $keys = $this->keys();
        $completed = $keys->reserve(self::KEY, self::alice(), self::request(), null);
        $keys->complete($completed, 200, null, 1);
        $other = '0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d';
        $lost = $keys->reserve($other, self::alice(), self::request(), null);
        $this->clock->modify('+61 seconds');
        $taken = $keys->reserve($other, self::alice(), self::request(), null);

        $keys->release($completed);
        $keys->release($lost);

        self::assertSame('completed', $keys->find(self::KEY)?->status);
        self::assertSame($taken->leaseToken, $keys->find($other)?->leaseToken);
    }

    public function test_a_key_is_kept_a_day_then_forgotten_and_reusable(): void
    {
        $keys = $this->keys();
        $keys->complete($keys->reserve(self::KEY, self::alice(), self::request(), null), 200, null, 1);
        $this->clock->modify('+86400 seconds');
        $kept = $keys->find(self::KEY);
        $this->clock->modify('+1 second');

        $reservation = $keys->reserve(self::KEY, new InMemoryUser('bob', null), self::request(), null);

        self::assertSame('completed', $kept?->status);
        self::assertSame('in_progress', $keys->find(self::KEY)?->status);
        self::assertFalse($reservation->completed);
    }

    public function test_a_new_key_deletes_nothing_and_the_purge_deletes_the_keys_older_than_a_day(): void
    {
        $keys = $this->keys();
        $keys->reserve(self::KEY, self::alice(), self::request(), null);
        $this->clock->modify('+86400 seconds');
        $keys->reserve('0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d', self::alice(), self::request(), null);
        $kept = $keys->purge();
        $this->clock->modify('+1 second');
        $keys->reserve('1a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d', self::alice(), self::request(), null);
        $before = $this->storedKeys();

        $deleted = $keys->purge();

        self::assertSame([0, 3, 1], [$kept, \count($before), $deleted]);
        self::assertSame(['0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d', '1a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d'], $this->storedKeys());
    }

    public function test_a_takeover_another_request_won_first_is_answered_from_the_winner(): void
    {
        $keys = $this->keys();
        $keys->reserve(self::KEY, self::alice(), self::request(), null);
        $this->clock->modify('+61 seconds');
        $connection = $this->entityManager->getConnection();
        QueryCountingMiddleware::beforeNextQueryMatching(static function (string $sql) use ($connection): bool {
            if (!str_starts_with($sql, 'UPDATE')) {
                return false;
            }
            $connection->executeStatement("UPDATE _acb_idempotency_key SET lease_token = 'winner', lease_expires_at = '2999-01-01 00:00:00'");

            return true;
        });

        try {
            $keys->reserve(self::KEY, self::alice(), self::request(), null);
            self::fail('The reservation was taken.');
        } catch (IdempotencyKeyException $exception) {
            self::assertSame(IdempotencyKeyException::IN_PROGRESS, $exception->reason);
        }
    }

    public function test_a_first_use_is_one_insert(): void
    {
        $keys = $this->keys();
        QueryCountingMiddleware::reset();

        $keys->reserve(self::KEY, self::alice(), self::request(), null);

        self::assertSame(['INSERT'], array_map(static fn (string $sql): string => strtok($sql, ' '), QueryCountingMiddleware::queries()));
    }

    /**
     * @return list<string>
     */
    private function storedKeys(): array
    {
        return array_map(strval(...), $this->entityManager->getConnection()->fetchFirstColumn('SELECT idempotency_key FROM _acb_idempotency_key ORDER BY idempotency_key'));
    }

    public function test_a_key_is_never_reserved_inside_a_transaction(): void
    {
        $keys = $this->keys();

        $this->expectException(\LogicException::class);

        $keys->transactional(static fn () => $keys->reserve(self::KEY, self::alice(), self::request(), null));
    }

    public function test_a_completion_in_a_transaction_that_rolls_back_leaves_the_key_in_progress(): void
    {
        $keys = $this->keys();
        $reservation = $keys->reserve(self::KEY, self::alice(), self::request(), null);

        try {
            $keys->transactional(static function () use ($keys, $reservation): void {
                $keys->complete($reservation, 200, null, 1);
                throw new \RuntimeException('The write failed.');
            });
        } catch (\RuntimeException) {
        }

        self::assertSame('in_progress', $keys->find(self::KEY)?->status);
        self::assertSame(7, $keys->transactional(static fn (): int => 7));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function validKeys(): iterable
    {
        yield 'bare' => [self::KEY, self::KEY];
        yield 'quoted' => ['"' . self::KEY . '"', self::KEY];
        yield 'upper case, padded' => [' ' . strtoupper(self::KEY) . ' ', self::KEY];
    }

    #[DataProvider('validKeys')]
    public function test_a_key_is_a_uuid_bare_or_quoted_in_lower_case(string $header, string $key): void
    {
        self::assertSame($key, IdempotencyKeys::parse($header));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidKeys(): iterable
    {
        yield 'empty' => [''];
        yield 'quotes only' => ['""'];
        yield 'not a uuid' => ['not-a-key'];
        yield 'braced' => ['{' . self::KEY . '}'];
        yield 'urn' => ['urn:uuid:' . self::KEY];
        yield 'one quote' => ['"' . self::KEY];
        yield 'no hyphens' => [str_replace('-', '', self::KEY)];
    }

    #[DataProvider('invalidKeys')]
    public function test_anything_else_is_an_invalid_key(string $header): void
    {
        $exception = $this->refusal(static fn () => IdempotencyKeys::parse($header));

        self::assertSame([IdempotencyKeyException::INVALID, 400, [], 'The Idempotency-Key header must be a UUID.'], [$exception->reason, $exception->getStatusCode(), $exception->first, $exception->getMessage()]);
    }

    public function test_a_lost_lease_is_a_409(): void
    {
        $exception = IdempotencyKeyException::leaseLost();

        self::assertSame([IdempotencyKeyException::LEASE_LOST, 409, [], []], [$exception->reason, $exception->getStatusCode(), $exception->first, $exception->getHeaders()]);
    }

    private function refusal(\Closure $call): IdempotencyKeyException
    {
        try {
            $call();
        } catch (IdempotencyKeyException $exception) {
            return $exception;
        }
        self::fail('No refusal was thrown.');
    }

    private function keys(): IdempotencyKeys
    {
        return new IdempotencyKeys(new IdempotencyKeyRepository(AttemptCounterDatabase::registry($this->entityManager)), $this->clock, 'secret');
    }

    private static function request(string $method = 'PATCH', string $uri = '/component/x', string $body = '{"html":"after"}'): Request
    {
        return Request::create($uri, $method, content: $body);
    }

    private static function alice(): UserInterface
    {
        return new InMemoryUser('alice', null);
    }

    private static function user(string $id, string $username = 'user'): AbstractUser
    {
        $user = new User($username, $username . '@example.com');
        (new \ReflectionProperty(AbstractUser::class, 'id'))->setValue($user, Uuid::fromString($id));

        return $user;
    }
}
