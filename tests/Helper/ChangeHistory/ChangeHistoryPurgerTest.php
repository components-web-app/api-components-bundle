<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Helper\ChangeHistory;

use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Command\PurgeChangeHistoryCommand;
use Silverback\ApiComponentsBundle\Helper\ChangeHistory\ChangeHistoryPurger;
use Silverback\ApiComponentsBundle\Helper\ChangeHistory\ChangeHistoryRecorder;
use Symfony\Component\Console\Tester\CommandTester;

final class ChangeHistoryPurgerTest extends TestCase
{
    use ChangeHistoryDatabaseTrait;

    private const array CONSOLE = ['userId' => null, 'username' => null, 'agentId' => null, 'agentName' => null];

    protected function setUp(): void
    {
        $this->setUpChangeHistoryDatabase();
    }

    public function test_entries_older_than_the_limit_are_deleted_in_chunks_except_the_latest_publish_of_each_resource(): void
    {
        $this->write('/kept', ChangeHistoryRecorder::PUBLISH);
        $this->write('/kept', ChangeHistoryRecorder::PUBLISH);
        $this->write('/other', ChangeHistoryRecorder::PUBLISH);
        $this->write(array_map(static fn (int $i): string => '/old/' . $i, range(1, 1100)), ChangeHistoryRecorder::UPDATE);
        $this->clock->modify('+29 days +23 hours');
        $this->write('/recent', ChangeHistoryRecorder::UPDATE);
        $this->clock->modify('+1 hour +1 second');

        self::assertSame(['expired' => 1101, 'overCap' => 0], $this->purger(30, 100)->purge());
        self::assertSame(['/kept', '/other', '/recent'], array_column($this->rows(), 'resource_iri'));
        self::assertSame('publish', $this->rows()[0]['kind']);
    }

    public function test_the_oldest_entries_over_the_limit_are_deleted_and_the_latest_publishes_stay_over_it(): void
    {
        $this->write('/published', ChangeHistoryRecorder::PUBLISH);
        $this->write(array_map(static fn (int $i): string => '/entry/' . $i, range(1, 101)), ChangeHistoryRecorder::UPDATE);
        $this->write('/scheduled', ChangeHistoryRecorder::SCHEDULE);

        self::assertSame(['expired' => 0, 'overCap' => 3], $this->purger(60, 100)->purge());
        $left = array_column($this->rows(), 'resource_iri');
        self::assertCount(100, $left);
        self::assertSame(['/published', '/entry/4'], \array_slice($left, 0, 2));
        self::assertSame('/scheduled', $left[99]);
        self::assertSame(['expired' => 0, 'overCap' => 0], $this->purger(60, 100)->purge());
    }

    public function test_entries_written_in_the_same_microsecond_are_purged_lowest_id_first_keeping_the_publish_with_the_highest_id(): void
    {
        $this->write(array_map(static fn (int $i): string => '/entry/' . $i, range(1, 99)), ChangeHistoryRecorder::UPDATE);
        $this->write('/published', ChangeHistoryRecorder::PUBLISH);
        $this->write('/published', ChangeHistoryRecorder::PUBLISH);
        $ids = $this->writeInOneMicrosecondWithIdsInReverse();

        self::assertSame(['expired' => 0, 'overCap' => 1], $this->purger(60, 100)->purge());
        self::assertSame(\array_slice($ids, 0, 100), array_reverse(array_column($this->rows(), 'id')));
    }

    public function test_limits_out_of_bounds_from_the_environment_fail_the_purge_before_anything_is_deleted(): void
    {
        $this->write('/a', ChangeHistoryRecorder::UPDATE);

        try {
            $this->purger('0', '100')->purge();
            self::fail('The purge ran with no days.');
        } catch (\InvalidArgumentException $exception) {
            self::assertSame('silverback_api_components.change_history.max_age_days must be an integer from 1 to 60; got 0.', $exception->getMessage());
        }
        self::assertCount(1, $this->rows());
    }

    public function test_the_command_says_how_many_entries_it_deleted(): void
    {
        $this->write('/old', ChangeHistoryRecorder::UPDATE);
        $this->clock->modify('+31 days');
        $this->write(array_map(static fn (int $i): string => '/entry/' . $i, range(1, 102)), ChangeHistoryRecorder::UPDATE);
        $tester = new CommandTester(new PurgeChangeHistoryCommand($this->purger('30', '100')));

        self::assertSame(0, $tester->execute([]));
        self::assertSame("Deleted 1 expired entries and 2 over the limit.\n", $tester->getDisplay());
        self::assertSame(PurgeChangeHistoryCommand::NAME, new PurgeChangeHistoryCommand($this->purger(30, 100))->getName());
    }

    /**
     * @param string|list<string> $iris
     */
    private function write(string|array $iris, string $kind): void
    {
        $this->writer()->write(array_map(static fn (string $iri): array => ['resourceIri' => $iri, 'resourceClass' => 'App\Component', 'kind' => $kind, 'label' => null, 'before' => [], 'after' => []], (array) $iris), self::CONSOLE, false);
    }

    private function purger(mixed $maxAgeDays, mixed $maxEntries): ChangeHistoryPurger
    {
        return new ChangeHistoryPurger($this->repository(), $this->clock, $maxAgeDays, $maxEntries);
    }
}
