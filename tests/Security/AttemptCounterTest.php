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
use Silverback\ApiComponentsBundle\Security\AttemptCounter;
use Silverback\ApiComponentsBundle\Tests\Doctrine\Extension\ORM\RouteDatabaseTrait;
use Symfony\Component\Clock\MockClock;

#[CoversClass(AttemptCounter::class)]
final class AttemptCounterTest extends TestCase
{
    use RouteDatabaseTrait;

    /** @var array<string, mixed> */
    private array $parameters;
    private ?string $file = null;
    private MockClock $clock;
    private EntityManager $entityManager;

    protected function setUp(): void
    {
        $this->parameters = self::connectionParameters();
        if ($this->parameters['memory'] ?? false) {
            $this->file = (string) tempnam(sys_get_temp_dir(), 'attempt-counter-');
            $this->parameters = ['driver' => 'pdo_sqlite', 'path' => $this->file];
        }
        $this->clock = new MockClock('2026-12-01 12:00:00');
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

    public function test_attempts_are_accepted_up_to_the_limit_and_then_refused_until_the_window_ends(): void
    {
        $counter = $this->counter();
        $results = [];
        for ($attempt = 0; $attempt < 4; ++$attempt) {
            $limit = $counter->consume('editor', 3, 900);
            $results[] = [$limit->isAccepted(), $limit->getRemainingTokens()];
        }
        $this->clock->modify('+899 seconds');
        $refused = $counter->consume('editor', 3, 900);
        $other = $counter->consume('other', 3, 900);
        $this->clock->modify('+1 second');
        $next = $counter->consume('editor', 3, 900);

        self::assertSame([[true, 2], [true, 1], [true, 0], [false, 0]], $results);
        self::assertSame([false, '2026-12-01 12:15:00'], [$refused->isAccepted(), $refused->getRetryAfter()->format('Y-m-d H:i:s')]);
        self::assertSame([true, 2], [$other->isAccepted(), $other->getRemainingTokens()]);
        self::assertSame([true, 2], [$next->isAccepted(), $next->getRemainingTokens()]);
        self::assertSame(['1', '1'], $this->counts());
    }

    public function test_the_count_is_shared_across_connections(): void
    {
        $counters = [$this->counter(), $this->counter(AttemptCounterDatabase::entityManager($this->parameters))];
        $accepted = 0;
        for ($attempt = 0; $attempt < 8; ++$attempt) {
            $accepted += $counters[$attempt % 2]->consume('editor', 5, 900)->isAccepted() ? 1 : 0;
        }

        self::assertSame(5, $accepted);
        self::assertSame(['5'], $this->counts());
    }

    public function test_a_refund_gives_back_one_attempt_and_never_goes_below_zero(): void
    {
        $counter = $this->counter();
        $counter->refund('editor');
        $counter->consume('editor', 3, 900);
        $counter->refund('editor');
        $counter->refund('editor');
        self::assertSame(['0'], $this->counts());

        $accepted = 0;
        for ($attempt = 0; $attempt < 5; ++$attempt) {
            $accepted += $counter->consume('editor', 3, 900)->isAccepted() ? 1 : 0;
        }
        self::assertSame(3, $accepted);
    }

    public function test_attempts_at_the_same_time_beyond_the_limit_are_refused(): void
    {
        $start = microtime(true) + 2;
        $processes = [];
        for ($attempt = 0; $attempt < 12; ++$attempt) {
            $process = proc_open([\PHP_BINARY, __DIR__ . '/assets/consume-attempt.php', 'editor', '5', (string) $start], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['ATTEMPT_COUNTER_DATABASE' => json_encode($this->parameters, \JSON_THROW_ON_ERROR)] + getenv());
            self::assertIsResource($process);
            $processes[] = [$process, $pipes];
        }
        $outputs = [];
        foreach ($processes as [$process, $pipes]) {
            $outputs[] = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
            proc_close($process);
        }

        $counts = array_count_values($outputs);
        ksort($counts);
        self::assertSame([0 => 7, 1 => 5], $counts, implode("\n", $outputs));
        self::assertSame(['5'], $this->counts());
    }

    private function counter(?EntityManager $entityManager = null): AttemptCounter
    {
        return new AttemptCounter(AttemptCounterDatabase::registry($entityManager ?? $this->entityManager), $this->clock);
    }

    /**
     * @return list<string>
     */
    private function counts(): array
    {
        return array_map(strval(...), $this->entityManager->getConnection()->fetchFirstColumn('SELECT attempt_count FROM _acb_attempt_counter ORDER BY attempt_key'));
    }
}
