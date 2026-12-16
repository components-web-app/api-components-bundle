<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Fixture\Load;

use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Silverback\ApiComponentsBundle\Fixture\CwaFixtureSummary;
use Silverback\ApiComponentsBundle\Fixture\Load\FixtureLoadLog;

class FixtureLoadLogTest extends TestCase
{
    /** @var list<array{string, string}> */
    private array $records = [];

    private function log(): FixtureLoadLog
    {
        $records = &$this->records;

        return new FixtureLoadLog(new class($records) extends AbstractLogger {
            /** @param list<array{string, string}> $records */
            public function __construct(private array &$records)
            {
            }

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->records[] = [(string) $level, (string) $message];
            }
        });
    }

    public function test_a_created_entity_is_counted_and_logged_at_debug(): void
    {
        $log = $this->log();

        $log->note(CwaFixtureSummary::CREATED, CwaFixtureSummary::PAGE, 'home');

        self::assertSame(1, $log->summary->count(CwaFixtureSummary::CREATED, CwaFixtureSummary::PAGE));
        self::assertSame([['debug', 'created page `home`']], $this->records);
    }

    public function test_a_kept_or_skipped_entity_is_counted_and_logged_at_notice_with_its_reason(): void
    {
        $log = $this->log();

        $log->note(CwaFixtureSummary::KEPT, CwaFixtureSummary::LAYOUT, 'main');
        $log->note(CwaFixtureSummary::SKIPPED, CwaFixtureSummary::ROUTE, '/about', 'path in use');

        self::assertSame(1, $log->summary->count(CwaFixtureSummary::KEPT, CwaFixtureSummary::LAYOUT));
        self::assertSame(1, $log->summary->count(CwaFixtureSummary::SKIPPED, CwaFixtureSummary::ROUTE, 'path in use'));
        self::assertSame([['notice', 'kept layout `main`'], ['notice', 'skipped route `/about` (path in use)']], $this->records);
    }

    public function test_skipped_positions_are_counted_together_and_name_their_group(): void
    {
        $log = $this->log();

        $log->skippedPositions(3, 'main', 'the page `home`');

        self::assertSame(3, $log->summary->count(CwaFixtureSummary::SKIPPED, CwaFixtureSummary::POSITION, 'group kept'));
        self::assertSame([['notice', 'The group `main` of the page `home` already exists, so its 3 scaffold positions were not created.']], $this->records);
    }

    public function test_messages_are_logged_at_their_level(): void
    {
        $log = $this->log();

        $log->debug('a');
        $log->notice('b');
        $log->info('c');

        self::assertSame([['debug', 'a'], ['notice', 'b'], ['info', 'c']], $this->records);
    }

    public function test_with_no_logger_it_still_counts(): void
    {
        $log = new FixtureLoadLog(null);

        $log->note(CwaFixtureSummary::SKIPPED, CwaFixtureSummary::COMPONENT, 'x');
        $log->notice('nothing to log to');

        self::assertSame(1, $log->summary->count(CwaFixtureSummary::SKIPPED, CwaFixtureSummary::COMPONENT));
    }
}
