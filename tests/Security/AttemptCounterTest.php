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
use Silverback\ApiComponentsBundle\Repository\Security\AttemptCountRepository;
use Silverback\ApiComponentsBundle\Security\AttemptCounter;
use Silverback\ApiComponentsBundle\Security\AttemptLimit;
use Silverback\ApiComponentsBundle\Tests\Doctrine\Extension\ORM\RouteDatabaseTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Doctrine\QueryCountingMiddleware;
use Symfony\Component\Clock\MockClock;

#[CoversClass(AttemptCounter::class)]
#[CoversClass(AttemptCountRepository::class)]
#[CoversClass(AttemptLimit::class)]
final class AttemptCounterTest extends TestCase
{
    use RouteDatabaseTrait;

    /** @var array<string, mixed> */
    private array $parameters;
    private ?string $file = null;
    private MockClock $clock;
    private EntityManager $entityManager;
    private string $timezone;

    protected function setUp(): void
    {
        $this->timezone = date_default_timezone_get();
        $this->parameters = self::connectionParameters();
        if ($this->parameters['memory'] ?? false) {
            $this->file = (string) tempnam(sys_get_temp_dir(), 'attempt-counter-');
            $this->parameters = ['driver' => 'pdo_sqlite', 'path' => $this->file];
        }
        $this->clock = new MockClock('2026-12-01 12:00:00', 'UTC');
        $this->entityManager = AttemptCounterDatabase::entityManager($this->parameters);
        AttemptCounterDatabase::recreateSchema($this->entityManager, false);
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->timezone);
        $this->entityManager->getConnection()->close();
        if (null !== $this->file) {
            unlink($this->file);
        }
    }

    public function test_attempts_are_accepted_up_to_the_limit_and_then_refused_until_the_window_ends(): void
    {
        $counter = $this->counter();
        $results = [];
        for ($attempt = 0; $attempt < 4; ++$attempt) {
            $limit = $counter->consume('editor', 3, 900);
            $results[] = [$limit->isAccepted(), $limit->getRemaining(), $limit->getWindowStart()->format(\DATE_ATOM)];
        }
        $this->clock->modify('+899 seconds');
        $refused = $counter->consume('editor', 3, 900);
        $other = $counter->consume('other', 3, 900);
        $this->clock->modify('+1 second');
        $next = $counter->consume('editor', 3, 900);

        self::assertSame(array_fill(0, 4, '2026-12-01T12:00:00+00:00'), array_column($results, 2));
        self::assertSame([[true, 2], [true, 1], [true, 0], [false, 0]], array_map(static fn (array $result): array => \array_slice($result, 0, 2), $results));
        self::assertSame([false, '2026-12-01T12:15:00+00:00'], [$refused->isAccepted(), $refused->getRetryAfter()->format(\DATE_ATOM)]);
        self::assertSame([true, 2], [$other->isAccepted(), $other->getRemaining()]);
        self::assertSame([true, 2, '2026-12-01T12:15:00+00:00'], [$next->isAccepted(), $next->getRemaining(), $next->getWindowStart()->format(\DATE_ATOM)]);
        self::assertSame(['1', '1'], array_values($this->counts()));
    }

    public function test_the_count_is_shared_across_connections(): void
    {
        $counters = [$this->counter(), $this->counter(AttemptCounterDatabase::entityManager($this->parameters))];
        $accepted = 0;
        for ($attempt = 0; $attempt < 8; ++$attempt) {
            $accepted += $counters[$attempt % 2]->consume('editor', 5, 900)->isAccepted() ? 1 : 0;
        }

        self::assertSame(5, $accepted);
        self::assertSame(['5'], array_values($this->counts()));
    }

    public function test_a_refund_gives_back_one_attempt_of_its_own_window_and_never_goes_below_zero(): void
    {
        $counter = $this->counter();
        $counter->refund('editor', $this->clock->now());
        $attempt = $counter->consume('editor', 3, 900);
        $counter->refund('editor', $attempt->getWindowStart());
        $counter->refund('editor', $attempt->getWindowStart());
        self::assertSame(['0'], array_values($this->counts()));

        $accepted = 0;
        for ($attempt = 0; $attempt < 5; ++$attempt) {
            $accepted += $counter->consume('editor', 3, 900)->isAccepted() ? 1 : 0;
        }
        self::assertSame(3, $accepted);
    }

    public function test_a_refund_of_an_attempt_from_a_window_that_has_ended_gives_nothing_back(): void
    {
        $counter = $this->counter();
        $old = $counter->consume('editor', 5, 900);
        $this->clock->modify('+900 seconds');
        $counter->consume('editor', 5, 900);
        $counter->refund('editor', $old->getWindowStart());

        self::assertSame(['1'], array_values($this->counts()));
    }

    public function test_windows_are_stored_and_compared_in_utc_whatever_the_zone_of_the_process_or_the_clock(): void
    {
        date_default_timezone_set('America/New_York');
        $tokyo = new MockClock('2026-12-01 21:00:00', 'Asia/Tokyo');
        $attempt = (new AttemptCounter(AttemptCounterDatabase::store($this->entityManager), $tokyo))->consume('editor', 1, 900);
        date_default_timezone_set('Europe/London');
        $london = new MockClock('2026-12-01 12:14:59', 'Europe/London');
        $refused = (new AttemptCounter(AttemptCounterDatabase::store(AttemptCounterDatabase::entityManager($this->parameters)), $london))->consume('editor', 1, 900);

        self::assertSame('2026-12-01T12:00:00+00:00', $attempt->getWindowStart()->format(\DATE_ATOM));
        self::assertSame([false, '2026-12-01T12:15:00+00:00'], [$refused->isAccepted(), $refused->getRetryAfter()->format(\DATE_ATOM)]);
        self::assertSame('2026-12-01 12:00:00', $this->entityManager->getConnection()->fetchOne('SELECT window_start FROM _acb_attempt_counter'));
    }

    public function test_a_key_with_no_row_has_no_window(): void
    {
        self::assertNull(AttemptCounterDatabase::store($this->entityManager)->findWindow('nobody'));
    }

    public function test_a_key_is_stored_as_its_hash_so_case_and_length_never_merge_two_keys(): void
    {
        $counter = $this->counter();
        $long = str_repeat('a', 300);
        foreach (['Editor', 'editor', $long . 'x', $long . 'y'] as $key) {
            $counter->consume($key, 1, 900);
        }

        $expected = array_fill_keys(array_map(static fn (string $key): string => hash('sha256', $key), ['Editor', 'editor', $long . 'x', $long . 'y']), '1');
        ksort($expected);
        self::assertSame($expected, $this->counts(true));
    }

    public function test_a_new_key_removes_the_rows_whose_window_started_more_than_a_day_ago(): void
    {
        $counter = $this->counter();
        $counter->consume('old', 1, 900);
        $this->clock->modify('+1 hour');
        $counter->consume('recent', 1, 900);
        $this->clock->modify('+23 hours');
        $counter->consume('recent', 1, 900);
        self::assertCount(2, $this->counts());

        $this->clock->modify('+1 second');
        $counter->consume('new', 1, 900);

        $expected = [hash('sha256', 'new'), hash('sha256', 'recent')];
        sort($expected);
        self::assertSame($expected, array_keys($this->counts(true)));
    }

    public function test_a_window_longer_than_rows_are_kept_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->counter()->consume('editor', 1, AttemptCounter::KEEP_SECONDS + 1);
    }

    public function test_a_refused_attempt_only_tries_its_update_and_reads_its_row(): void
    {
        $counter = $this->counter();
        $counter->consume('editor', 1, 900);
        QueryCountingMiddleware::reset();
        $counter->consume('editor', 1, 900);

        self::assertSame(['UPDATE', 'SELECT'], array_map(static fn (string $sql): string => strtok($sql, ' '), QueryCountingMiddleware::queriesOnTable('_acb_attempt_counter')));
    }

    public function test_an_attempt_whose_update_found_no_row_is_counted_when_another_connection_creates_the_row_before_it_reads_it(): void
    {
        $other = $this->counter(AttemptCounterDatabase::entityManager($this->parameters));
        $counter = $this->counter(AttemptCounterDatabase::entityManager($this->parameters, new BeforeFirstStatementMiddleware('SELECT', static fn () => $other->consume('editor', 5, 900))));

        $attempt = $counter->consume('editor', 5, 900);

        self::assertSame([true, 3], [$attempt->isAccepted(), $attempt->getRemaining()]);
        self::assertSame(['2'], array_values($this->counts()));
    }

    public function test_an_attempt_whose_insert_loses_to_another_connection_is_counted_on_the_row_that_connection_created(): void
    {
        $other = $this->counter(AttemptCounterDatabase::entityManager($this->parameters));
        $counter = $this->counter(AttemptCounterDatabase::entityManager($this->parameters, new BeforeFirstStatementMiddleware('INSERT', static fn () => $other->consume('editor', 5, 900))));

        $attempt = $counter->consume('editor', 5, 900);

        self::assertSame([true, 3], [$attempt->isAccepted(), $attempt->getRemaining()]);
        self::assertSame(['2'], array_values($this->counts()));
    }

    public function test_the_counter_refuses_to_run_inside_a_transaction_that_could_roll_the_attempt_back(): void
    {
        $counter = $this->counter();
        $connection = $this->entityManager->getConnection();
        $refused = [];
        $connection->beginTransaction();
        foreach ([static fn () => $counter->consume('editor', 1, 900), fn () => $counter->refund('editor', $this->clock->now())] as $call) {
            try {
                $call();
            } catch (\LogicException $exception) {
                $refused[] = $exception->getMessage();
            }
        }
        $connection->rollBack();

        self::assertSame(array_fill(0, 2, 'The attempt counter must not run inside a transaction, which could roll the attempt back.'), $refused);
        self::assertSame([], $this->counts());
    }

    public function test_attempts_at_the_same_time_beyond_the_limit_are_refused(): void
    {
        $start = microtime(true) + 2;
        $processes = [];
        for ($attempt = 0; $attempt < 12; ++$attempt) {
            $processes[] = $this->consumeInAnotherProcess(5, $start);
        }
        $outputs = [];
        $errors = [];
        foreach ($processes as [$process, $pipes]) {
            $outputs[] = (string) stream_get_contents($pipes[1]);
            $errors[] = (string) stream_get_contents($pipes[2]);
            proc_close($process);
        }

        $counts = array_count_values($outputs);
        ksort($counts);
        self::assertSame([0 => 7, 1 => 5], $counts, implode("\n", $errors));
        self::assertSame(['5'], array_values($this->counts()));
    }

    public function test_an_attempt_waits_for_another_connection_holding_the_row_at_the_limit_and_is_then_refused(): void
    {
        $this->clock = new MockClock();
        $counter = $this->counter();
        for ($attempt = 0; $attempt < 4; ++$attempt) {
            $counter->consume('editor', 5, 900);
        }
        $holder = AttemptCounterDatabase::entityManager($this->parameters)->getConnection();
        $holder->beginTransaction();
        $holder->executeStatement('UPDATE _acb_attempt_counter SET attempt_count = attempt_count + 1');

        [$process, $pipes] = $this->consumeInAnotherProcess(5, microtime(true));
        usleep(1500000);
        $waiting = proc_get_status($process)['running'];
        $holder->commit();
        $output = (string) stream_get_contents($pipes[1]);
        $error = (string) stream_get_contents($pipes[2]);
        proc_close($process);

        self::assertTrue($waiting, 'The attempt did not wait for the row.');
        self::assertSame('0', $output, $error);
        self::assertSame(['5'], array_values($this->counts()));
    }

    /**
     * @return array{resource, array<int, resource>}
     */
    private function consumeInAnotherProcess(int $limit, float $start): array
    {
        $process = proc_open([\PHP_BINARY, '-d', 'display_errors=stderr', __DIR__ . '/assets/consume-attempt.php', 'editor', (string) $limit, (string) $start], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['ATTEMPT_COUNTER_DATABASE' => json_encode($this->parameters, \JSON_THROW_ON_ERROR)] + getenv());
        self::assertIsResource($process);

        return [$process, $pipes];
    }

    private function counter(?EntityManager $entityManager = null): AttemptCounter
    {
        return new AttemptCounter(AttemptCounterDatabase::store($entityManager ?? $this->entityManager), $this->clock);
    }

    /**
     * @return array<string, string>
     */
    private function counts(bool $byKey = false): array
    {
        $rows = $this->entityManager->getConnection()->fetchAllKeyValue('SELECT attempt_key, attempt_count FROM _acb_attempt_counter ORDER BY attempt_key');

        return array_map(strval(...), $byKey ? $rows : array_values($rows));
    }
}
