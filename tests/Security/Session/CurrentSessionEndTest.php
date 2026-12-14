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

use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\RefreshToken\Storage\LiveSession;
use Silverback\ApiComponentsBundle\RefreshToken\Storage\RefreshTokenStorageInterface;
use Silverback\ApiComponentsBundle\Security\Session\CurrentSessionEnd;
use Silverback\ApiComponentsBundle\Security\Session\SessionMaxAge;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

final class CurrentSessionEndTest extends TestCase
{
    public function test_a_remembered_session_ends_its_maximum_age_after_it_started_in_utc_without_asking_the_storage(): void
    {
        $storage = $this->createMock(RefreshTokenStorageInterface::class);
        $storage->expects(self::never())->method('findLive');
        $end = new CurrentSessionEnd(self::tokenStorage('abc'), $storage, new SessionMaxAge(7));

        $end->remember('abc', new LiveSession(startedAt: new \DateTimeImmutable('2026-12-01 12:00:00', new \DateTimeZone('Europe/Paris'))));

        self::assertSame('2026-12-08T11:00:00+00:00', $end->endsAt()?->format(\DateTimeInterface::RFC3339));
    }

    public function test_a_session_not_remembered_is_read_once_from_the_storage(): void
    {
        $user = new User();
        $storage = $this->createMock(RefreshTokenStorageInterface::class);
        $storage->expects(self::once())->method('findLive')->with($user, 'abc')->willReturn(new LiveSession(startedAt: new \DateTimeImmutable('2026-12-01 12:00:00', new \DateTimeZone('UTC'))));
        $end = new CurrentSessionEnd(self::tokenStorage('abc', $user), $storage, new SessionMaxAge(1));

        $end->endsAt();

        self::assertSame('2026-12-02T12:00:00+00:00', $end->endsAt()?->format(\DateTimeInterface::RFC3339));
    }

    public function test_another_session_remembered_is_not_the_current_one(): void
    {
        $storage = $this->createMock(RefreshTokenStorageInterface::class);
        $storage->expects(self::once())->method('findLive')->with(self::anything(), 'abc')->willReturn(null);
        $end = new CurrentSessionEnd(self::tokenStorage('abc'), $storage, new SessionMaxAge(7));

        $end->remember('other', new LiveSession(startedAt: new \DateTimeImmutable()));

        self::assertNull($end->endsAt());
    }

    public function test_there_is_no_end_without_a_maximum_age(): void
    {
        $storage = $this->createMock(RefreshTokenStorageInterface::class);
        $storage->expects(self::never())->method('findLive');
        $end = new CurrentSessionEnd(self::tokenStorage('abc'), $storage, new SessionMaxAge(null));

        $end->remember('abc', new LiveSession(startedAt: new \DateTimeImmutable()));

        self::assertNull($end->endsAt());
    }

    public function test_there_is_no_end_for_a_token_with_no_session_or_no_token(): void
    {
        $storage = $this->createMock(RefreshTokenStorageInterface::class);
        $storage->expects(self::never())->method('findLive');

        self::assertSame([null, null, null], [
            (new CurrentSessionEnd(self::tokenStorage(null), $storage, new SessionMaxAge(7)))->endsAt(),
            (new CurrentSessionEnd(self::tokenStorage(['abc']), $storage, new SessionMaxAge(7)))->endsAt(),
            (new CurrentSessionEnd(new TokenStorage(), $storage, new SessionMaxAge(7)))->endsAt(),
        ]);
    }

    public function test_a_session_started_before_its_start_was_recorded_has_no_end(): void
    {
        $end = new CurrentSessionEnd(self::tokenStorage('abc'), $this->createStub(RefreshTokenStorageInterface::class), new SessionMaxAge(7));

        $end->remember('abc', new LiveSession());

        self::assertNull($end->endsAt());
    }

    public function test_a_reset_forgets_the_remembered_sessions(): void
    {
        $storage = $this->createMock(RefreshTokenStorageInterface::class);
        $storage->expects(self::once())->method('findLive')->willReturn(null);
        $end = new CurrentSessionEnd(self::tokenStorage('abc'), $storage, new SessionMaxAge(7));
        $end->remember('abc', new LiveSession(startedAt: new \DateTimeImmutable()));

        $end->reset();

        self::assertNull($end->endsAt());
    }

    private static function tokenStorage(mixed $sessionId, ?User $user = null): TokenStorage
    {
        $token = new UsernamePasswordToken($user ?? new User(), 'main');
        if (null !== $sessionId) {
            $token->setAttribute('sid', $sessionId);
        }
        $tokenStorage = new TokenStorage();
        $tokenStorage->setToken($token);

        return $tokenStorage;
    }
}
