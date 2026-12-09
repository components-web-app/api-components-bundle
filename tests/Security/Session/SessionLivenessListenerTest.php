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
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\RefreshToken\Storage\RefreshTokenStorageInterface;
use Silverback\ApiComponentsBundle\Security\Session\SessionLivenessListener;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

final class SessionLivenessListenerTest extends TestCase
{
    public function test_a_jwt_of_a_live_session_is_accepted(): void
    {
        $user = new User();
        $storage = $this->createMock(RefreshTokenStorageInterface::class);
        $storage->expects(self::once())->method('isLive')->with($user, 'abc')->willReturn(true);

        (new SessionLivenessListener($storage))->onJWTAuthenticated(new JWTAuthenticatedEvent(['sid' => 'abc'], new UsernamePasswordToken($user, 'main')));
    }

    public function test_a_jwt_of_an_ended_session_is_refused(): void
    {
        $storage = $this->createStub(RefreshTokenStorageInterface::class);
        $storage->method('isLive')->willReturn(false);

        $this->expectException(InvalidTokenException::class);
        (new SessionLivenessListener($storage))->onJWTAuthenticated(new JWTAuthenticatedEvent(['sid' => 'abc'], new UsernamePasswordToken(new User(), 'main')));
    }

    public function test_signing_out_is_never_refused_for_an_ended_session(): void
    {
        $storage = $this->createMock(RefreshTokenStorageInterface::class);
        $storage->expects(self::never())->method('isLive');
        $requestStack = new RequestStack();
        $request = Request::create('/logout', 'POST');
        $request->attributes->set('_route', SessionLivenessListener::LOGOUT_ROUTE);
        $requestStack->push($request);

        (new SessionLivenessListener($storage, $requestStack))->onJWTAuthenticated(new JWTAuthenticatedEvent([], new UsernamePasswordToken(new User(), 'main')));
    }

    public function test_a_jwt_with_no_session_is_refused_without_asking_the_storage(): void
    {
        $storage = $this->createMock(RefreshTokenStorageInterface::class);
        $storage->expects(self::never())->method('isLive');

        $this->expectException(InvalidTokenException::class);
        (new SessionLivenessListener($storage))->onJWTAuthenticated(new JWTAuthenticatedEvent(['sid' => 1], new UsernamePasswordToken(new User(), 'main')));
    }
}
