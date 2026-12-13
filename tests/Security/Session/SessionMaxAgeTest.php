<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Security\Session;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\RefreshToken\Storage\LiveSession;
use Silverback\ApiComponentsBundle\Security\Session\SessionMaxAge;

final class SessionMaxAgeTest extends TestCase
{
    /**
     * @return iterable<string, array{int|string|null, ?int}>
     */
    public static function days(): iterable
    {
        yield 'seven by default' => [SessionMaxAge::DEFAULT_DAYS, 7];
        yield 'one day' => [1, 1];
        yield 'a year' => [365, 365];
        yield 'from the environment' => ['30', 30];
        yield 'no limit' => [null, null];
        yield 'an empty value is no limit' => ['', null];
    }

    #[DataProvider('days')]
    public function test_the_maximum_age_is_whole_days_or_none(int|string|null $days, ?int $expected): void
    {
        self::assertSame($expected, (new SessionMaxAge($days))->days);
    }

    public function test_the_default_is_seven_days(): void
    {
        self::assertSame(7, (new SessionMaxAge())->days);
    }

    /**
     * @return iterable<string, array{int|string}>
     */
    public static function invalidDays(): iterable
    {
        yield 'zero' => [0];
        yield 'over a year' => [366];
        yield 'zero from the environment' => ['0'];
        yield 'over a year from the environment' => ['366'];
        yield 'not a number' => ['abc'];
        yield 'a fraction' => ['1.5'];
        yield 'a number with text after it' => ['7 days'];
        yield 'a number with text before it' => ['x7'];
    }

    #[DataProvider('invalidDays')]
    public function test_any_other_value_is_refused(int|string $days): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('silverback_api_components.user.session_max_age_days must be a whole number of days from 1 to 365, or empty for no limit, got "%s".', $days));

        new SessionMaxAge($days);
    }

    public function test_a_session_ends_its_maximum_age_after_it_started(): void
    {
        $startedAt = new \DateTimeImmutable('2026-12-01 09:30:00', new \DateTimeZone('UTC'));

        self::assertEquals(new \DateTimeImmutable('2026-12-08 09:30:00', new \DateTimeZone('UTC')), (new SessionMaxAge(7))->endsAt(new LiveSession(startedAt: $startedAt)));
    }

    public function test_a_session_has_no_end_with_no_limit_or_no_start(): void
    {
        self::assertSame([null, null], [
            (new SessionMaxAge(null))->endsAt(new LiveSession(startedAt: new \DateTimeImmutable())),
            (new SessionMaxAge(7))->endsAt(new LiveSession()),
        ]);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function ages(): iterable
    {
        yield 'a second before its end' => ['2026-12-08 09:29:59', false];
        yield 'at its end' => ['2026-12-08 09:30:00', true];
        yield 'after its end' => ['2026-12-08 09:30:01', true];
    }

    #[DataProvider('ages')]
    public function test_a_session_is_too_old_from_the_moment_it_ends(string $now, bool $reached): void
    {
        $session = new LiveSession(startedAt: new \DateTimeImmutable('2026-12-01 09:30:00', new \DateTimeZone('UTC')));

        self::assertSame($reached, (new SessionMaxAge(7))->isReached($session, new \DateTimeImmutable($now, new \DateTimeZone('UTC'))));
    }

    public function test_a_session_with_no_limit_or_no_start_is_never_too_old(): void
    {
        $now = new \DateTimeImmutable('+10 years');

        self::assertSame([false, false], [
            (new SessionMaxAge(null))->isReached(new LiveSession(startedAt: new \DateTimeImmutable('-1 year')), $now),
            (new SessionMaxAge(1))->isReached(new LiveSession(), $now),
        ]);
    }
}
