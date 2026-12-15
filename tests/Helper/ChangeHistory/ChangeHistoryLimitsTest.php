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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Helper\ChangeHistory\ChangeHistoryLimits;

final class ChangeHistoryLimitsTest extends TestCase
{
    public function test_limits_at_their_bounds_are_kept(): void
    {
        $lowest = new ChangeHistoryLimits(1, 100);
        $highest = new ChangeHistoryLimits(60, 50000);

        self::assertSame([1, 100, 60, 50000], [$lowest->maxAgeDays, $lowest->maxEntries, $highest->maxAgeDays, $highest->maxEntries]);
    }

    public function test_limits_from_the_environment_are_read_as_integers(): void
    {
        $limits = new ChangeHistoryLimits('30', '10000');

        self::assertSame([30, 10000], [$limits->maxAgeDays, $limits->maxEntries]);
    }

    /**
     * @return iterable<string, array{mixed, mixed, string}>
     */
    public static function invalidLimits(): iterable
    {
        yield 'no days' => [0, 100, 'silverback_api_components.change_history.max_age_days must be an integer from 1 to 60; got 0.'];
        yield 'too many days' => [61, 100, 'silverback_api_components.change_history.max_age_days must be an integer from 1 to 60; got 61.'];
        yield 'days that are not a number' => ['thirty', 100, "silverback_api_components.change_history.max_age_days must be an integer from 1 to 60; got 'thirty'."];
        yield 'negative days' => ['-1', 100, "silverback_api_components.change_history.max_age_days must be an integer from 1 to 60; got '-1'."];
        yield 'days as a float' => [1.5, 100, 'silverback_api_components.change_history.max_age_days must be an integer from 1 to 60; got 1.5.'];
        yield 'days as a list' => [[1], 100, 'silverback_api_components.change_history.max_age_days must be an integer from 1 to 60; got array.'];
        yield 'too few entries' => [1, 99, 'silverback_api_components.change_history.max_entries must be an integer from 100 to 50000; got 99.'];
        yield 'too many entries' => [1, 50001, 'silverback_api_components.change_history.max_entries must be an integer from 100 to 50000; got 50001.'];
        yield 'entries with a trailing space' => [1, '100 ', "silverback_api_components.change_history.max_entries must be an integer from 100 to 50000; got '100 '."];
        yield 'entries with a leading line' => [1, "x\n100", "silverback_api_components.change_history.max_entries must be an integer from 100 to 50000; got 'x\n100'."];
    }

    #[DataProvider('invalidLimits')]
    public function test_a_limit_out_of_bounds_is_refused_at_run_time(mixed $maxAgeDays, mixed $maxEntries, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        new ChangeHistoryLimits($maxAgeDays, $maxEntries);
    }
}
