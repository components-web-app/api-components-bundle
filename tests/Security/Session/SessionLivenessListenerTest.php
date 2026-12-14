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

use Lexik\Bundle\JWTAuthenticationBundle\Event\JWTAuthenticatedEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Exception\InvalidTokenException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Realtime\ApiResource\RealtimeEvent;
use Silverback\ApiComponentsBundle\RefreshToken\Storage\LiveSession;
use Silverback\ApiComponentsBundle\RefreshToken\Storage\RefreshTokenStorageInterface;
use Silverback\ApiComponentsBundle\Security\AdminRoles;
use Silverback\ApiComponentsBundle\Security\Session\CurrentSessionEnd;
use Silverback\ApiComponentsBundle\Security\Session\IdleSessionGuard;
use Silverback\ApiComponentsBundle\Security\Session\IdleTimeout;
use Silverback\ApiComponentsBundle\Security\Session\SessionEndedException;
use Silverback\ApiComponentsBundle\Security\Session\SessionLivenessListener;
use Silverback\ApiComponentsBundle\Security\Session\SessionMaxAge;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Role\RoleHierarchy;

final class SessionLivenessListenerTest extends TestCase
{
    private MockClock $clock;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-01 12:00:00', 'UTC');
    }

    public function test_a_jwt_of_a_live_session_is_accepted(): void
    {
        $user = new User();
        $storage = $this->createMock(RefreshTokenStorageInterface::class);
        $storage->expects(self::once())->method('findLive')->with($user, 'abc')->willReturn(new LiveSession());
        $storage->expects(self::never())->method('recordActivity');

        (new SessionLivenessListener($storage))->onJWTAuthenticated(self::event($user));
    }

    public function test_a_jwt_of_an_ended_session_is_refused(): void
    {
        $storage = $this->createMock(RefreshTokenStorageInterface::class);
        $storage->method('findLive')->willReturn(null);
        $storage->expects(self::never())->method('expire');
        $storage->expects(self::never())->method('recordActivity');

        self::assertSame(IdleTimeout::REVOKED_REASON, self::refusal(fn () => (new SessionLivenessListener($storage, self::requestStack(), $this->guard($storage)))->onJWTAuthenticated(self::event(new User()))));
    }

    public function test_signing_out_is_never_refused_for_an_ended_session(): void
    {
        $storage = $this->createMock(RefreshTokenStorageInterface::class);
        $storage->expects(self::never())->method('findLive');

        (new SessionLivenessListener($storage, self::requestStack(SessionLivenessListener::LOGOUT_ROUTE)))->onJWTAuthenticated(new JWTAuthenticatedEvent([], new UsernamePasswordToken(new User(), 'main')));
    }

    public function test_a_jwt_with_no_session_is_refused_without_asking_the_storage(): void
    {
        $storage = $this->createMock(RefreshTokenStorageInterface::class);
        $storage->expects(self::never())->method('findLive');

        self::assertSame(IdleTimeout::REVOKED_REASON, self::refusal(static fn () => (new SessionLivenessListener($storage))->onJWTAuthenticated(new JWTAuthenticatedEvent(['sid' => 1], new UsernamePasswordToken(new User(), 'main')))));
    }

    public function test_a_jwt_of_an_idle_session_is_refused_and_the_session_ended(): void
    {
        $user = (new User())->setRoles(['ROLE_CMS_ADMIN']);
        $storage = $this->createMock(RefreshTokenStorageInterface::class);
        $storage->method('findLive')->willReturn(new LiveSession($this->clock->now()->modify('-31 minutes')));
        $storage->expects(self::once())->method('expire')->with($user, 'abc');
        $storage->expects(self::never())->method('recordActivity');

        self::assertSame(IdleTimeout::REASON, self::refusal(fn () => (new SessionLivenessListener($storage, self::requestStack(), $this->guard($storage)))->onJWTAuthenticated(self::event($user))));
    }

    public function test_a_jwt_of_a_session_past_its_maximum_age_is_refused_and_the_session_ended(): void
    {
        $user = (new User())->setRoles(['ROLE_USER']);
        $storage = $this->createMock(RefreshTokenStorageInterface::class);
        $storage->method('findLive')->willReturn(new LiveSession($this->clock->now(), startedAt: $this->clock->now()->modify('-7 days')));
        $storage->expects(self::once())->method('expire')->with($user, 'abc');
        $storage->expects(self::never())->method('recordActivity');

        self::assertSame(SessionMaxAge::REASON, self::refusal(fn () => (new SessionLivenessListener($storage, self::requestStack(), $this->guard($storage)))->onJWTAuthenticated(self::event($user))));
    }

    public function test_a_jwt_of_a_session_past_its_maximum_age_and_idle_names_the_maximum_age(): void
    {
        $user = (new User())->setRoles(['ROLE_CMS_ADMIN']);
        $storage = $this->createMock(RefreshTokenStorageInterface::class);
        $storage->method('findLive')->willReturn(new LiveSession($this->clock->now()->modify('-2 hours'), startedAt: $this->clock->now()->modify('-8 days')));
        $storage->expects(self::once())->method('expire')->with($user, 'abc');

        self::assertSame(SessionMaxAge::REASON, self::refusal(fn () => (new SessionLivenessListener($storage, self::requestStack(), $this->guard($storage)))->onJWTAuthenticated(self::event($user))));
    }

    public function test_a_jwt_of_a_session_within_its_maximum_age_is_accepted(): void
    {
        $user = (new User())->setRoles(['ROLE_USER']);
        $storage = $this->createMock(RefreshTokenStorageInterface::class);
        $storage->method('findLive')->willReturn(new LiveSession($this->clock->now(), startedAt: $this->clock->now()->modify('-7 days +1 second')));
        $storage->expects(self::never())->method('expire');

        (new SessionLivenessListener($storage, self::requestStack(), $this->guard($storage)))->onJWTAuthenticated(self::event($user));
    }

    public function test_an_accepted_session_is_remembered_as_the_current_one(): void
    {
        $user = (new User())->setRoles(['ROLE_USER']);
        $storage = $this->createMock(RefreshTokenStorageInterface::class);
        $storage->expects(self::once())->method('findLive')->willReturn(new LiveSession($this->clock->now(), startedAt: $this->clock->now()->modify('-1 day')));
        $end = new CurrentSessionEnd(self::tokenStorage($user), $storage, new SessionMaxAge(7));

        (new SessionLivenessListener($storage, new RequestStack(), $this->guard($storage), $end))->onJWTAuthenticated(self::event($user));

        self::assertSame('2026-12-07T12:00:00+00:00', $end->endsAt()?->format(\DateTimeInterface::RFC3339));
    }

    public function test_a_refused_session_is_not_remembered(): void
    {
        $user = (new User())->setRoles(['ROLE_USER']);
        $storage = $this->createStub(RefreshTokenStorageInterface::class);
        $storage->method('findLive')->willReturn(new LiveSession($this->clock->now(), startedAt: $this->clock->now()->modify('-8 days')));
        $end = new CurrentSessionEnd(self::tokenStorage($user), $this->createStub(RefreshTokenStorageInterface::class), new SessionMaxAge(7));

        self::assertSame(SessionMaxAge::REASON, self::refusal(fn () => (new SessionLivenessListener($storage, self::requestStack(), $this->guard($storage), $end))->onJWTAuthenticated(self::event($user))));
        self::assertNull($end->endsAt());
    }

    /**
     * @return iterable<string, array{?string, ?string, ?string, bool}>
     */
    public static function activity(): iterable
    {
        yield 'a request after a minute' => ['-61 seconds', null, null, true];
        yield 'a request with no activity recorded yet' => [null, null, null, true];
        yield 'a request within a minute' => ['-59 seconds', null, null, false];
        yield 'a background request' => ['-10 minutes', '1', null, false];
        yield 'a request whose background header is not 1' => ['-10 minutes', 'true', null, true];
        yield 'a realtime event' => ['-10 minutes', null, RealtimeEvent::OPERATION_NAME, false];
        yield 'another route' => ['-10 minutes', null, 'api_components_me', true];
    }

    #[DataProvider('activity')]
    public function test_a_request_records_activity_unless_it_is_background_or_within_a_minute(?string $lastActivity, ?string $background, ?string $route, bool $recorded): void
    {
        $user = (new User())->setRoles(['ROLE_CMS_ADMIN']);
        $storage = $this->createMock(RefreshTokenStorageInterface::class);
        $storage->method('findLive')->willReturn(new LiveSession(null === $lastActivity ? null : $this->clock->now()->modify($lastActivity)));
        $storage->expects($recorded ? self::once() : self::never())->method('recordActivity')->with($user, 'abc', $this->clock->now());
        $storage->expects(self::never())->method('expire');

        (new SessionLivenessListener($storage, self::requestStack($route, $background), $this->guard($storage)))->onJWTAuthenticated(self::event($user));
    }

    public function test_no_activity_is_recorded_without_a_request(): void
    {
        $storage = $this->createMock(RefreshTokenStorageInterface::class);
        $storage->method('findLive')->willReturn(new LiveSession());
        $storage->expects(self::never())->method('recordActivity');

        (new SessionLivenessListener($storage, new RequestStack(), $this->guard($storage)))->onJWTAuthenticated(self::event(new User()));
    }

    public function test_a_realtime_event_and_a_background_header_are_background(): void
    {
        self::assertSame([true, true, false, false], [
            SessionLivenessListener::isBackground(self::request(RealtimeEvent::OPERATION_NAME, null)),
            SessionLivenessListener::isBackground(self::request(null, '1')),
            SessionLivenessListener::isBackground(self::request(null, '0')),
            SessionLivenessListener::isBackground(self::request(null, null)),
        ]);
    }

    private function guard(RefreshTokenStorageInterface $storage): IdleSessionGuard
    {
        return new IdleSessionGuard($storage, new IdleTimeout(new RoleHierarchy(AdminRoles::HIERARCHY)), $this->clock, null, new SessionMaxAge(7));
    }

    private static function tokenStorage(User $user): TokenStorage
    {
        $token = new UsernamePasswordToken($user, 'main');
        $token->setAttribute('sid', 'abc');
        $tokenStorage = new TokenStorage();
        $tokenStorage->setToken($token);

        return $tokenStorage;
    }

    private static function event(User $user): JWTAuthenticatedEvent
    {
        return new JWTAuthenticatedEvent(['sid' => 'abc'], new UsernamePasswordToken($user, 'main'));
    }

    private static function requestStack(?string $route = null, ?string $background = null): RequestStack
    {
        $requestStack = new RequestStack();
        $requestStack->push(self::request($route, $background));

        return $requestStack;
    }

    private static function request(?string $route, ?string $background): Request
    {
        $request = Request::create('/me');
        $request->attributes->set('_route', $route);
        if (null !== $background) {
            $request->headers->set(SessionLivenessListener::BACKGROUND_HEADER, $background);
        }

        return $request;
    }

    private static function refusal(\Closure $authenticate): ?string
    {
        try {
            $authenticate();
        } catch (InvalidTokenException $exception) {
            return SessionEndedException::find($exception)?->reason;
        }
        self::fail('The JWT was accepted.');
    }
}
