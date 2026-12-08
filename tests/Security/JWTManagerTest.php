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

use Lexik\Bundle\JWTAuthenticationBundle\Exception\JWTDecodeFailureException;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\RefreshToken\Storage\RefreshTokenStorageInterface;
use Silverback\ApiComponentsBundle\Security\AccessTokenRefreshChecker;
use Silverback\ApiComponentsBundle\Security\JWTManager;
use Silverback\ApiComponentsBundle\Security\UserChecker;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Core\User\UserProviderInterface;

class JWTManagerTest extends TestCase
{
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
}
