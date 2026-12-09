<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\RefreshToken\Storage;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\RefreshToken\Storage\LiveSession;

final class LiveSessionTest extends TestCase
{
    /**
     * @return iterable<string, array{?string, ?int, bool}>
     */
    public static function activity(): iterable
    {
        yield 'never recorded' => [null, null, true];
        yield 'a minute and a second ago' => ['2026-12-01 11:58:59', 61, true];
        yield 'exactly a minute ago' => ['2026-12-01 11:59:00', 60, true];
        yield 'fifty-nine seconds ago' => ['2026-12-01 11:59:01', 59, false];
        yield 'now' => ['2026-12-01 12:00:00', 0, false];
    }

    #[DataProvider('activity')]
    public function test_activity_is_due_at_most_once_a_minute(?string $lastActivityAt, ?int $seconds, bool $isDue): void
    {
        $session = new LiveSession(null === $lastActivityAt ? null : new \DateTimeImmutable($lastActivityAt, new \DateTimeZone('UTC')));
        $now = new \DateTimeImmutable('2026-12-01 13:00:00', new \DateTimeZone('Europe/Paris'));

        self::assertSame([$seconds, $isDue], [$session->secondsSinceActivity($now), $session->isActivityDue($now)]);
    }

    public function test_a_session_carries_no_user_state_unless_the_storage_gives_it(): void
    {
        $session = new LiveSession();

        self::assertSame([null, null, null], [$session->lastActivityAt, $session->roles, $session->idleTimeoutMinutes]);
    }
}
