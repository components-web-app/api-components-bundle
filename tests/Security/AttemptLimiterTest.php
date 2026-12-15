<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Security;

use Doctrine\ORM\EntityManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Silverback\ApiComponentsBundle\Exception\AttemptLimitException;
use Silverback\ApiComponentsBundle\Exception\LoginThrottledException;
use Silverback\ApiComponentsBundle\Security\Attempt;
use Silverback\ApiComponentsBundle\Security\AttemptCounter;
use Silverback\ApiComponentsBundle\Security\AttemptLimiter;
use Silverback\ApiComponentsBundle\Security\AttemptPolicy;
use Symfony\Component\Clock\MockClock;

#[CoversClass(AttemptLimiter::class)]
#[CoversClass(AttemptPolicy::class)]
#[CoversClass(Attempt::class)]
#[CoversClass(AttemptLimitException::class)]
#[CoversClass(LoginThrottledException::class)]
final class AttemptLimiterTest extends TestCase
{
    private EntityManager $entityManager;
    private MockClock $clock;

    protected function setUp(): void
    {
        $this->entityManager = AttemptCounterDatabase::entityManager(['driver' => 'pdo_sqlite', 'memory' => true]);
        AttemptCounterDatabase::recreateSchema($this->entityManager, true);
        $this->clock = new MockClock('2026-12-15 10:00:00 UTC');
    }

    public function test_an_accepted_attempt_names_its_key_what_is_left_and_the_window_to_give_back(): void
    {
        $policy = self::policy(limit: 3);

        $attempt = $this->limiter()->attempt($policy, 'alice');

        self::assertSame($policy, $attempt->policy);
        self::assertSame('prefix:alice', $attempt->key);
        self::assertSame(2, $attempt->remaining);
        self::assertEquals(new \DateTimeImmutable('2026-12-15 10:00:00 UTC'), $attempt->windowStart);
    }

    public function test_a_refused_attempt_throws_the_policys_reason_and_message_with_the_seconds_left_in_its_window(): void
    {
        $limiter = $this->limiter();
        $limiter->attempt(self::policy(), 'alice');
        $this->clock->sleep(20);

        try {
            $limiter->attempt(self::policy(), 'alice');
            self::fail('The second attempt was accepted.');
        } catch (AttemptLimitException $exception) {
            self::assertSame(['reason', 'Try later.', 40, ['Retry-After' => 40], null], [$exception->reason, $exception->getMessage(), $exception->retryAfterSeconds, $exception->getHeaders(), $exception->until]);
        }
    }

    public function test_a_policy_that_shows_its_end_names_when_its_window_ends(): void
    {
        $limiter = $this->limiter();
        $policy = self::policy(showsUntil: true);
        $limiter->attempt($policy, 'alice');

        try {
            $limiter->attempt($policy, 'alice');
            self::fail('The second attempt was accepted.');
        } catch (AttemptLimitException $exception) {
            self::assertEquals(new \DateTimeImmutable('2026-12-15 10:01:00 UTC'), $exception->until);
        }
    }

    public function test_a_refused_attempt_waits_at_least_a_second_even_when_its_window_has_passed(): void
    {
        $limiter = new AttemptLimiter(new AttemptCounter(AttemptCounterDatabase::registry($this->entityManager), $this->clock), new MockClock('2026-12-15 11:00:00 UTC'));
        $limiter->attempt(self::policy(), 'alice');

        $this->expectExceptionObject(new AttemptLimitException('reason', 1, 'Try later.'));

        $limiter->attempt(self::policy(), 'alice');
    }

    public function test_a_refund_gives_the_attempt_back(): void
    {
        $limiter = $this->limiter();
        $first = $limiter->attempt(self::policy(limit: 2), 'alice');
        $limiter->attempt(self::policy(limit: 2), 'alice');

        $limiter->refund($first);

        self::assertSame(0, $limiter->attempt(self::policy(limit: 2), 'alice')->remaining);
        $this->expectException(AttemptLimitException::class);
        $limiter->attempt(self::policy(limit: 2), 'alice');
    }

    public function test_attempts_taken_together_give_back_the_earlier_ones_when_a_later_one_is_refused(): void
    {
        $limiter = $this->limiter();
        $limiter->attempt(self::policy(prefix: 'user:'), 'alice');

        try {
            $limiter->attemptAll([[self::policy(prefix: 'network:', limit: 2), 'home'], [self::policy(prefix: 'user:'), 'alice']]);
            self::fail('The user attempt was accepted.');
        } catch (AttemptLimitException) {
        }

        self::assertSame([1, 0], array_map(static fn (Attempt $attempt): int => $attempt->remaining, $limiter->attemptAll([[self::policy(prefix: 'network:', limit: 2), 'home'], [self::policy(prefix: 'other:'), 'alice']])));
    }

    public function test_an_attempt_that_cannot_be_counted_fails_closed_unless_its_policy_fails_open(): void
    {
        $logged = [];
        $limiter = $this->limiter($logged);
        $this->entityManager->getConnection()->beginTransaction();

        $open = $limiter->attempt(self::policy(failOpen: true), 'alice');
        try {
            $limiter->attempt(self::policy(), 'alice');
            self::fail('A policy that fails closed let an uncounted attempt through.');
        } catch (\LogicException $exception) {
            self::assertNotInstanceOf(AttemptLimitException::class, $exception);
        }
        $this->entityManager->getConnection()->rollBack();

        self::assertEquals(new Attempt(self::policy(failOpen: true), 'prefix:alice', 0, null), $open);
        self::assertSame([['error', 'An attempt limit could not be counted, so the request was let through ({exception}).', ['exception' => \LogicException::class]]], $logged);
    }

    public function test_an_attempt_that_cannot_be_given_back_is_logged_when_its_policy_fails_open_and_thrown_otherwise(): void
    {
        $logged = [];
        $limiter = $this->limiter($logged);
        $open = $limiter->attempt(self::policy(failOpen: true), 'alice');
        $closed = $limiter->attempt(self::policy(prefix: 'closed:'), 'alice');
        $this->entityManager->getConnection()->beginTransaction();

        $limiter->refund($open, new Attempt(self::policy(), 'uncounted', 0, null));
        try {
            $limiter->refund($closed);
            self::fail('A policy that fails closed hid a refund that was not made.');
        } catch (\LogicException) {
        }
        $this->entityManager->getConnection()->rollBack();

        self::assertSame([['error', 'An attempt could not be given back ({exception}).', ['exception' => \LogicException::class]]], $logged);
    }

    public function test_a_throttled_sign_in_names_the_minutes_to_wait_rounded_up(): void
    {
        self::assertSame(1, new LoginThrottledException(60)->getMessageData()['%minutes%']);
        self::assertSame(2, new LoginThrottledException(61)->getMessageData()['%minutes%']);
        self::assertSame(2, new LoginThrottledException(120)->getMessageData()['%minutes%']);
        self::assertSame(121, new LoginThrottledException(121)->retryAfter);
    }

    private static function policy(string $prefix = 'prefix:', int $limit = 1, bool $failOpen = false, bool $showsUntil = false): AttemptPolicy
    {
        return new AttemptPolicy($prefix, $limit, 60, 'reason', 'Try later.', $failOpen, $showsUntil);
    }

    /**
     * @param list<array{string, string, array<string, mixed>}> $logged
     */
    private function limiter(array &$logged = []): AttemptLimiter
    {
        $logger = new class($logged) extends AbstractLogger {
            /** @param list<array{string, string, array<string, mixed>}> $logged */
            public function __construct(private array &$logged)
            {
            }

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->logged[] = [(string) $level, (string) $message, $context];
            }
        };

        return new AttemptLimiter(new AttemptCounter(AttemptCounterDatabase::registry($this->entityManager), $this->clock), $this->clock, $logger);
    }
}
