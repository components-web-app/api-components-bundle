<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Security\EventListener;

use Lexik\Bundle\JWTAuthenticationBundle\Security\Http\Cookie\JWTCookieProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Mercure\MercureAuthorization;
use Silverback\ApiComponentsBundle\RefreshToken\Storage\RefreshTokenStorageInterface;
use Silverback\ApiComponentsBundle\Security\EventListener\LogoutListener;
use Silverback\ApiComponentsBundle\Security\JWTManager;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\NullToken;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Http\Event\LogoutEvent;

class LogoutListenerTest extends TestCase
{
    private const string MERCURE_COOKIE = '__Secure-mercure_access_token';

    public function test_a_logout_clears_the_jwt_and_mercure_cookies(): void
    {
        $event = $this->logout(true);

        self::assertSame(['api_components', self::MERCURE_COOKIE], $this->cookieNames($event));
        self::assertSame(200, $event->getResponse()?->getStatusCode());
    }

    public function test_a_logout_on_a_host_with_no_mercure_cookie_clears_only_the_jwt_cookie(): void
    {
        $event = $this->logout(false);

        self::assertSame(['api_components'], $this->cookieNames($event));
        self::assertSame(200, $event->getResponse()?->getStatusCode());
    }

    public function test_a_logout_ends_only_the_session_of_the_token(): void
    {
        $user = new InMemoryUser('user', null);
        $token = new UsernamePasswordToken($user, 'main');
        $token->setAttribute(JWTManager::SESSION_CLAIM, 'session');
        $storage = $this->createMock(RefreshTokenStorageInterface::class);
        $storage->expects(self::once())->method('expire')->with(self::identicalTo($user), 'session');
        $storage->expects(self::never())->method('expireAll');
        $storage->expects(self::never())->method('expireAllUsers');

        $this->logout(true, $token, $storage);
    }

    #[DataProvider('tokensWithNoSession')]
    public function test_a_logout_with_no_session_never_touches_a_refresh_token_and_clears_the_cookies(?TokenInterface $token): void
    {
        $storage = $this->createMock(RefreshTokenStorageInterface::class);
        $storage->expects(self::never())->method(self::anything());

        $event = $this->logout(true, $token, $storage);

        self::assertSame(['api_components', self::MERCURE_COOKIE], $this->cookieNames($event));
        self::assertSame(200, $event->getResponse()?->getStatusCode());
    }

    /**
     * @return iterable<string, array{?TokenInterface}>
     */
    public static function tokensWithNoSession(): iterable
    {
        $withoutSession = new UsernamePasswordToken(new InMemoryUser('user', null), 'main');
        $withNullSession = clone $withoutSession;
        $withNullSession->setAttribute(JWTManager::SESSION_CLAIM, null);

        yield 'no token' => [null];
        yield 'a token with no user' => [new NullToken()];
        yield 'a user whose token was authenticated another way' => [$withoutSession];
        yield 'a user whose token has no session' => [$withNullSession];
    }

    private function logout(bool $mercureCookie, ?TokenInterface $token = new NullToken(), ?RefreshTokenStorageInterface $storage = null): LogoutEvent
    {
        $mercure = $this->createStub(MercureAuthorization::class);
        $mercure->method('getClearAuthorizationCookie')->willReturn($mercureCookie ? Cookie::create(self::MERCURE_COOKIE, null, 1, '/.well-known/mercure') : null);
        $event = new LogoutEvent(new Request(), $token);

        (new LogoutListener($storage ?? $this->createStub(RefreshTokenStorageInterface::class), new JWTCookieProvider('api_components'), $mercure))($event);

        return $event;
    }

    /**
     * @return list<string>
     */
    private function cookieNames(LogoutEvent $event): array
    {
        return array_map(static fn (Cookie $cookie): string => $cookie->getName(), $event->getResponse()?->headers->getCookies() ?? []);
    }
}
