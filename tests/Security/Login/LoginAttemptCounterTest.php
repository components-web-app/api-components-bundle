<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Security\Login;

use Doctrine\ORM\EntityManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Silverback\ApiComponentsBundle\Security\AttemptCounter;
use Silverback\ApiComponentsBundle\Security\Login\LoginAttempt;
use Silverback\ApiComponentsBundle\Security\Login\LoginAttemptCounter;
use Silverback\ApiComponentsBundle\Security\Login\LoginThrottledException;
use Silverback\ApiComponentsBundle\Tests\Security\AttemptCounterDatabase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;

#[CoversClass(LoginAttemptCounter::class)]
#[CoversClass(LoginThrottledException::class)]
final class LoginAttemptCounterTest extends TestCase
{
    private EntityManager $entityManager;

    protected function setUp(): void
    {
        $this->entityManager = AttemptCounterDatabase::entityManager(['driver' => 'pdo_sqlite', 'memory' => true]);
        AttemptCounterDatabase::recreateSchema($this->entityManager, true);
    }

    public function test_an_accepted_attempt_has_nothing_to_wait_for_and_a_window_to_give_back(): void
    {
        $attempt = $this->counter()->consume('alice', 1, 60);

        self::assertTrue($attempt->accepted);
        self::assertSame(0, $attempt->retryAfter);
        self::assertSame('alice', $attempt->key);
        self::assertNotNull($attempt->windowStart);
    }

    public function test_a_refused_attempt_waits_at_least_a_second_even_when_its_window_has_passed(): void
    {
        $counter = $this->counter(new MockClock('+1 hour'));
        $counter->consume('alice', 1, 60);

        $attempt = $counter->consume('alice', 1, 60);

        self::assertFalse($attempt->accepted);
        self::assertSame(1, $attempt->retryAfter);
    }

    public function test_an_attempt_that_cannot_be_counted_is_let_through_with_nothing_to_give_back_and_logged(): void
    {
        $logged = [];

        $attempt = $this->counter(logged: $logged)->consume('alice', 0, 60);

        self::assertEquals(new LoginAttempt('alice', true, 0, null), $attempt);
        self::assertSame([['error', 'An attempt limit could not be counted, so the request was let through ({exception}).', ['exception' => \InvalidArgumentException::class]]], $logged);
    }

    public function test_without_a_logger_a_failure_to_count_or_give_back_is_still_let_through(): void
    {
        $counter = new LoginAttemptCounter(new AttemptCounter(AttemptCounterDatabase::registry($this->entityManager), new NativeClock()));
        $attempt = $counter->consume('alice', 1, 60);
        $this->entityManager->getConnection()->beginTransaction();

        $counter->refund($attempt);

        $this->entityManager->getConnection()->rollBack();
        self::assertSame(0, $counter->consume('alice', 0, 60)->retryAfter);
    }

    public function test_a_throttled_sign_in_names_the_minutes_to_wait_rounded_up(): void
    {
        self::assertSame(1, new LoginThrottledException(60)->getMessageData()['%minutes%']);
        self::assertSame(2, new LoginThrottledException(61)->getMessageData()['%minutes%']);
        self::assertSame(2, new LoginThrottledException(120)->getMessageData()['%minutes%']);
        self::assertSame(121, new LoginThrottledException(121)->retryAfter);
    }

    /**
     * @param list<array{string, string, array<string, mixed>}> $logged
     */
    private function counter(?MockClock $clock = null, array &$logged = []): LoginAttemptCounter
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

        return new LoginAttemptCounter(new AttemptCounter(AttemptCounterDatabase::registry($this->entityManager), new NativeClock()), $clock ?? new NativeClock(), $logger);
    }
}
