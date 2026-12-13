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

use Lcobucci\JWT\Configuration;
use Lcobucci\JWT\Signer\Hmac\Sha256;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lexik\Bundle\JWTAuthenticationBundle\Exception\JWTDecodeFailureException;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\KeyLoader\KeyLoaderInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\AuditLog\AuditLog;
use Silverback\ApiComponentsBundle\RefreshToken\Storage\RefreshTokenStorageInterface;
use Silverback\ApiComponentsBundle\Security\AccessTokenRefreshChecker;
use Silverback\ApiComponentsBundle\Security\AdminRoles;
use Silverback\ApiComponentsBundle\Security\JWTManager;
use Silverback\ApiComponentsBundle\Security\Session\IdleSessionGuard;
use Silverback\ApiComponentsBundle\Security\Session\IdleTimeout;
use Silverback\ApiComponentsBundle\Security\Session\SessionEndedException;
use Silverback\ApiComponentsBundle\Security\Session\SessionMaxAge;
use Silverback\ApiComponentsBundle\Security\UserChecker;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\Tests\Security\Session\SessionDatabaseTrait;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Role\RoleHierarchy;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Core\User\UserProviderInterface;

class JWTManagerTest extends TestCase
{
    use SessionDatabaseTrait;

    public function test_decode_returns_the_decorated_payload(): void
    {
        $token = $this->createStub(TokenInterface::class);
        $decorated = $this->createMock(JWTTokenManagerInterface::class);
        $decorated->expects(self::once())->method('decode')->with($token)->willReturn(['username' => 'user']);

        $manager = new JWTManager($decorated, $this->createStub(EventDispatcherInterface::class), $this->createStub(UserProviderInterface::class), $this->createStub(RefreshTokenStorageInterface::class), new AccessTokenRefreshChecker(), new UserChecker());

        self::assertSame(['username' => 'user'], $manager->decode($token));
    }

    public function test_decode_propagates_an_expired_token_without_refreshing_it(): void
    {
        $expired = new JWTDecodeFailureException(JWTDecodeFailureException::EXPIRED_TOKEN, 'Expired JWT Token', null, ['username' => 'user']);
        $decorated = $this->createMock(JWTTokenManagerInterface::class);
        $decorated->expects(self::once())->method('decode')->willThrowException($expired);
        $decorated->method('getUserIdClaim')->willReturn('username');

        $userProvider = $this->createMock(UserProviderInterface::class);
        $userProvider->expects(self::never())->method('loadUserByIdentifier');
        $storage = $this->createMock(RefreshTokenStorageInterface::class);
        $storage->expects(self::never())->method(self::anything());

        $manager = new JWTManager($decorated, $this->createStub(EventDispatcherInterface::class), $userProvider, $storage, new AccessTokenRefreshChecker(), new UserChecker());

        $this->expectExceptionObject($expired);
        $manager->decode($this->createStub(TokenInterface::class));
    }

    public function test_create_starts_a_new_random_session_each_time_and_puts_its_id_in_the_token(): void
    {
        $user = new InMemoryUser('user', null);
        $decorated = $this->createStub(JWTTokenManagerInterface::class);
        $decorated->method('createFromPayload')->willReturnCallback(static fn (InMemoryUser $user, array $payload): string => json_encode([$user->getUserIdentifier(), $payload], \JSON_THROW_ON_ERROR));
        $sessions = [];
        $storage = $this->createStub(RefreshTokenStorageInterface::class);
        $storage->method('create')->willReturnCallback(static function (InMemoryUser $user, string $sessionId) use (&$sessions): void {
            $sessions[] = $sessionId;
        });
        $manager = new JWTManager($decorated, $this->createStub(EventDispatcherInterface::class), $this->createStub(UserProviderInterface::class), $storage, new AccessTokenRefreshChecker(), new UserChecker());

        $tokens = [$manager->create($user), $manager->create($user)];

        self::assertCount(2, array_unique($sessions));
        foreach ($sessions as $index => $session) {
            self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $session);
            self::assertSame(json_encode(['user', ['sid' => $session]]), $tokens[$index]);
        }
    }

    public function test_an_expired_jwt_of_a_live_session_within_its_limit_is_refreshed(): void
    {
        $this->setUpSessionDatabase();
        $user = $this->persistUser('editor', ['ROLE_CMS_ADMIN']);
        $this->persistRefreshToken($user, 'live', '+1 minute', '-29 minutes');

        self::assertSame(['refreshed' => 'new-token'], $this->refreshingManager($user, true)->parse($this->expiredToken()));

        self::assertGreaterThan(new \DateTimeImmutable('+30 minutes'), new \DateTimeImmutable((string) $this->entityManager->getConnection()->fetchOne('SELECT expired_at FROM _acb_refresh_token WHERE session_id = ?', ['live'])));
        self::assertSame([], $this->auditRows());
    }

    public function test_an_expired_jwt_of_an_idle_session_is_not_refreshed_and_the_session_ends(): void
    {
        $this->setUpSessionDatabase();
        $user = $this->persistUser('editor', ['ROLE_CMS_ADMIN']);
        $this->persistRefreshToken($user, 'live', '+1 hour', '-31 minutes');

        try {
            $this->refreshingManager($user, true)->parse($this->expiredToken());
            self::fail('The JWT was refreshed.');
        } catch (JWTDecodeFailureException $exception) {
            self::assertSame([JWTDecodeFailureException::INVALID_TOKEN, IdleTimeout::REASON], [$exception->getReason(), SessionEndedException::find($exception)?->reason]);
        }

        self::assertTrue($this->sessions()['live']['expired']);
        self::assertSame([[AuditLog::FAILURE, IdleTimeout::REASON]], array_map(static fn (array $row): array => [$row['outcome'], $row['reason']], $this->auditRows()));
    }

    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function endedSessions(): iterable
    {
        yield 'an ended session' => ['-1 second', '-1 minute'];
        yield 'an ended session that is also idle' => ['-1 second', '-2 hours'];
    }

    #[DataProvider('endedSessions')]
    public function test_an_expired_jwt_of_an_ended_session_is_recorded_as_revoked(string $expiresAt, ?string $lastActivityAt): void
    {
        $this->setUpSessionDatabase();
        $user = $this->persistUser('editor', ['ROLE_CMS_ADMIN']);
        $this->persistRefreshToken($user, 'live', $expiresAt, $lastActivityAt);

        try {
            $this->refreshingManager($user, true)->parse($this->expiredToken());
            self::fail('The JWT was refreshed.');
        } catch (JWTDecodeFailureException $exception) {
            self::assertSame([JWTDecodeFailureException::INVALID_TOKEN, IdleTimeout::REVOKED_REASON, true], [$exception->getReason(), SessionEndedException::find($exception)?->reason, SessionEndedException::find($exception)?->recorded]);
        }

        self::assertSame([[AuditLog::SESSION_REFRESH, AuditLog::FAILURE, IdleTimeout::REVOKED_REASON]], array_map(static fn (array $row): array => [$row['event'], $row['outcome'], $row['reason']], $this->auditRows()));
    }

    public function test_an_expired_jwt_is_refreshed_no_later_than_the_end_of_the_sessions_maximum_age(): void
    {
        $this->setUpSessionDatabase();
        $user = $this->persistUser('editor', ['ROLE_CMS_ADMIN']);
        $this->persistRefreshToken($user, 'live', '+1 minute', '-1 minute', '-7 days +30 minutes');

        self::assertSame(['refreshed' => 'new-token'], $this->refreshingManager($user, true)->parse($this->expiredToken()));

        self::assertEqualsWithDelta(time() + 1800, new \DateTimeImmutable((string) $this->entityManager->getConnection()->fetchOne('SELECT expired_at FROM _acb_refresh_token WHERE session_id = ?', ['live']))->getTimestamp(), 5);
        self::assertSame([], $this->auditRows());
    }

    public function test_an_expired_jwt_of_a_session_past_its_maximum_age_is_not_refreshed_and_the_session_ends(): void
    {
        $this->setUpSessionDatabase();
        $user = $this->persistUser('editor', ['ROLE_CMS_ADMIN']);
        $this->persistRefreshToken($user, 'live', '+1 hour', '-1 minute', '-7 days -1 second');

        try {
            $this->refreshingManager($user, true)->parse($this->expiredToken());
            self::fail('The JWT was refreshed.');
        } catch (JWTDecodeFailureException $exception) {
            self::assertSame([JWTDecodeFailureException::INVALID_TOKEN, SessionMaxAge::REASON], [$exception->getReason(), SessionEndedException::find($exception)?->reason]);
        }

        self::assertTrue($this->sessions()['live']['expired']);
        self::assertSame([[AuditLog::SESSION_REFRESH, AuditLog::FAILURE, SessionMaxAge::REASON]], array_map(static fn (array $row): array => [$row['event'], $row['outcome'], $row['reason']], $this->auditRows()));
    }

    public function test_a_session_past_its_maximum_age_and_idle_is_recorded_as_past_its_maximum_age(): void
    {
        $this->setUpSessionDatabase();
        $user = $this->persistUser('editor', ['ROLE_CMS_ADMIN']);
        $this->persistRefreshToken($user, 'live', '+1 hour', '-2 hours', '-8 days');

        try {
            $this->refreshingManager($user, true)->parse($this->expiredToken());
            self::fail('The JWT was refreshed.');
        } catch (JWTDecodeFailureException $exception) {
            self::assertSame(SessionMaxAge::REASON, SessionEndedException::find($exception)?->reason);
        }

        self::assertSame([SessionMaxAge::REASON], array_column($this->auditRows(), 'reason'));
    }

    public function test_without_a_guard_a_session_past_its_maximum_age_is_still_refreshed_for_the_whole_ttl(): void
    {
        $this->setUpSessionDatabase();
        $user = $this->persistUser('editor', ['ROLE_CMS_ADMIN']);
        $this->persistRefreshToken($user, 'live', '+1 minute', '-1 minute', '-30 days');

        self::assertSame(['refreshed' => 'new-token'], $this->refreshingManager($user, false)->parse($this->expiredToken()));

        self::assertEqualsWithDelta(time() + 3600, new \DateTimeImmutable((string) $this->entityManager->getConnection()->fetchOne('SELECT expired_at FROM _acb_refresh_token WHERE session_id = ?', ['live']))->getTimestamp(), 5);
    }

    public function test_an_expired_jwt_of_a_disabled_user_is_revoked(): void
    {
        $this->setUpSessionDatabase();
        $user = $this->persistUser('editor', ['ROLE_CMS_ADMIN'])->setEnabled(false);
        $this->persistRefreshToken($user, 'live');

        try {
            $this->refreshingManager($user, true)->parse($this->expiredToken());
            self::fail('The JWT was refreshed.');
        } catch (JWTDecodeFailureException $exception) {
            self::assertSame([JWTDecodeFailureException::INVALID_TOKEN, IdleTimeout::REVOKED_REASON, false], [$exception->getReason(), SessionEndedException::find($exception)?->reason, SessionEndedException::find($exception)?->recorded]);
        }
    }

    public function test_without_an_idle_guard_an_idle_session_is_still_refreshed(): void
    {
        $this->setUpSessionDatabase();
        $user = $this->persistUser('editor', ['ROLE_CMS_ADMIN']);
        $this->persistRefreshToken($user, 'live', '+1 hour', '-2 hours');

        self::assertSame(['refreshed' => 'new-token'], $this->refreshingManager($user, false)->parse($this->expiredToken()));
    }

    private function refreshingManager(User $user, bool $guarded): JWTManager
    {
        $secret = $this->secret ??= bin2hex(random_bytes(16));
        $decorated = $this->createStub(JWTTokenManagerInterface::class);
        $decorated->method('getUserIdClaim')->willReturn('username');
        $decorated->method('createFromPayload')->willReturn('new-token');
        $decorated->method('parse')->willReturnCallback(static function (string $token): array {
            if ('new-token' !== $token) {
                throw new JWTDecodeFailureException(JWTDecodeFailureException::EXPIRED_TOKEN, 'Expired JWT Token', null, ['username' => 'editor', 'sid' => 'live']);
            }

            return ['refreshed' => $token];
        });
        $userProvider = $this->createStub(UserProviderInterface::class);
        $userProvider->method('loadUserByIdentifier')->willReturn($user);
        $keyLoader = $this->createStub(KeyLoaderInterface::class);
        $keyLoader->method('loadKey')->willReturn($secret);
        $guard = $guarded ? new IdleSessionGuard($this->storage, new IdleTimeout(new RoleHierarchy(AdminRoles::HIERARCHY)), $this->clock, $this->auditLog, new SessionMaxAge()) : null;

        return new JWTManager($decorated, new EventDispatcher(), $userProvider, $this->storage, new AccessTokenRefreshChecker($keyLoader, 'HS256'), new UserChecker(), null, $guard, $this->auditLog);
    }

    private function expiredToken(): string
    {
        $configuration = Configuration::forSymmetricSigner(new Sha256(), InMemory::plainText($this->secret ??= bin2hex(random_bytes(16))));

        return $configuration->builder()->issuedAt(new \DateTimeImmutable('-2 hours'))->expiresAt(new \DateTimeImmutable('-1 hour'))->getToken($configuration->signer(), $configuration->signingKey())->toString();
    }

    private ?string $secret = null;
}
