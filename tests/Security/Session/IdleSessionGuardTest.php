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
use Silverback\ApiComponentsBundle\AuditLog\AuditLog;
use Silverback\ApiComponentsBundle\RefreshToken\Storage\LiveSession;
use Silverback\ApiComponentsBundle\Security\AdminRoles;
use Silverback\ApiComponentsBundle\Security\Session\IdleSessionGuard;
use Silverback\ApiComponentsBundle\Security\Session\IdleTimeout;
use Silverback\ApiComponentsBundle\Security\Session\SessionMaxAge;
use Symfony\Component\Security\Core\Role\RoleHierarchy;

final class IdleSessionGuardTest extends TestCase
{
    use SessionDatabaseTrait;

    protected function setUp(): void
    {
        $this->setUpSessionDatabase();
    }

    public function test_an_idle_session_is_ended_and_recorded(): void
    {
        $user = $this->persistUser('editor', ['ROLE_CMS_ADMIN']);
        $this->persistRefreshToken($user, 'idle');
        $this->persistRefreshToken($user, 'other');

        self::assertTrue($this->guard()->endIfIdle($user, 'idle', new LiveSession($this->clock->now()->modify('-31 minutes'))));

        self::assertSame(['idle' => true, 'other' => false], array_map(static fn (array $session): bool => $session['expired'], $this->sessions()));
        self::assertSame([['event' => AuditLog::SESSION_REFRESH, 'outcome' => AuditLog::FAILURE, 'reason' => IdleTimeout::REASON, 'target_iri' => '/users/' . $user->getId()]], $this->auditRows());
    }

    public function test_a_session_within_its_limit_is_left_alone(): void
    {
        $user = $this->persistUser('editor', ['ROLE_CMS_ADMIN']);
        $this->persistRefreshToken($user, 'active');

        self::assertFalse($this->guard()->endIfIdle($user, 'active', new LiveSession($this->clock->now()->modify('-30 minutes'))));

        self::assertFalse($this->sessions()['active']['expired']);
        self::assertSame([], $this->auditRows());
    }

    public function test_an_idle_session_is_ended_without_an_audit_log(): void
    {
        $user = $this->persistUser('editor', ['ROLE_CMS_ADMIN']);
        $this->persistRefreshToken($user, 'idle');

        self::assertTrue(new IdleSessionGuard($this->storage, self::idleTimeout(), $this->clock)->endIfIdle($user, 'idle', new LiveSession($this->clock->now()->modify('-31 minutes'))));

        self::assertTrue($this->sessions()['idle']['expired']);
    }

    public function test_a_session_past_its_maximum_age_is_ended_and_recorded(): void
    {
        $user = $this->persistUser('editor', ['ROLE_CMS_ADMIN']);
        $this->persistRefreshToken($user, 'old');
        $this->persistRefreshToken($user, 'other');

        self::assertTrue($this->guard()->endIfTooOld($user, 'old', new LiveSession($this->clock->now(), startedAt: $this->clock->now()->modify('-7 days'))));

        self::assertSame(['old' => true, 'other' => false], array_map(static fn (array $session): bool => $session['expired'], $this->sessions()));
        self::assertSame([['event' => AuditLog::SESSION_REFRESH, 'outcome' => AuditLog::FAILURE, 'reason' => SessionMaxAge::REASON, 'target_iri' => '/users/' . $user->getId()]], $this->auditRows());
    }

    public function test_a_session_within_its_maximum_age_is_left_alone(): void
    {
        $user = $this->persistUser('editor', ['ROLE_CMS_ADMIN']);
        $this->persistRefreshToken($user, 'young');

        self::assertFalse($this->guard()->endIfTooOld($user, 'young', new LiveSession($this->clock->now(), startedAt: $this->clock->now()->modify('-7 days +1 second'))));

        self::assertFalse($this->sessions()['young']['expired']);
        self::assertSame([], $this->auditRows());
    }

    public function test_with_no_maximum_age_a_session_is_never_too_old_and_has_no_end(): void
    {
        $user = $this->persistUser('editor', ['ROLE_CMS_ADMIN']);
        $this->persistRefreshToken($user, 'old');
        $session = new LiveSession($this->clock->now(), startedAt: $this->clock->now()->modify('-1 year'));
        $guard = new IdleSessionGuard($this->storage, self::idleTimeout(), $this->clock, $this->auditLog);

        self::assertSame([false, null], [$guard->endIfTooOld($user, 'old', $session), $guard->endsAt($session)]);
        self::assertFalse($this->sessions()['old']['expired']);
    }

    public function test_a_session_ends_its_maximum_age_after_it_started(): void
    {
        $startedAt = new \DateTimeImmutable('2026-12-01 09:30:00', new \DateTimeZone('UTC'));

        self::assertEquals(new \DateTimeImmutable('2026-12-08 09:30:00', new \DateTimeZone('UTC')), $this->guard()->endsAt(new LiveSession(startedAt: $startedAt)));
    }

    public function test_now_is_the_clocks(): void
    {
        self::assertEquals($this->clock->now(), $this->guard()->now());
    }

    private function guard(): IdleSessionGuard
    {
        return new IdleSessionGuard($this->storage, self::idleTimeout(), $this->clock, $this->auditLog, new SessionMaxAge(7));
    }

    private static function idleTimeout(): IdleTimeout
    {
        return new IdleTimeout(new RoleHierarchy(AdminRoles::HIERARCHY));
    }
}
