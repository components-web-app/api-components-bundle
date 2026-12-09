<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Security\Login;

use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Security\Login\LoginFailureHandler;
use Silverback\ApiComponentsBundle\Security\Login\LoginThrottledException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Core\Exception\TooManyLoginAttemptsAuthenticationException;
use Symfony\Component\Security\Http\Authentication\AuthenticationFailureHandlerInterface;

final class LoginFailureHandlerTest extends TestCase
{
    public function test_a_throttled_sign_in_is_a_private_429_with_its_reason_and_retry_after(): void
    {
        $response = $this->handler()->onAuthenticationFailure(new Request(), new LoginThrottledException(321));

        self::assertSame(429, $response->getStatusCode());
        self::assertSame('321', $response->headers->get('Retry-After'));
        self::assertSame('application/problem+json', $response->headers->get('Content-Type'));
        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
        self::assertSame(['title' => 'An error occurred', 'status' => 429, 'detail' => 'Too many sign-in attempts. Try again later.', 'reason' => 'too_many_attempts'], json_decode((string) $response->getContent(), true));
    }

    public function test_symfonys_own_login_throttling_is_answered_the_same_way_in_whole_minutes(): void
    {
        $response = $this->handler()->onAuthenticationFailure(new Request(), new TooManyLoginAttemptsAuthenticationException(3));

        self::assertSame(429, $response->getStatusCode());
        self::assertSame('180', $response->headers->get('Retry-After'));
        self::assertSame('too_many_attempts', json_decode((string) $response->getContent(), true)['reason']);
    }

    public function test_symfonys_login_throttling_with_no_minutes_asks_for_one_minute(): void
    {
        $response = $this->handler()->onAuthenticationFailure(new Request(), new TooManyLoginAttemptsAuthenticationException());

        self::assertSame('60', $response->headers->get('Retry-After'));
    }

    public function test_a_throttle_wrapped_in_another_failure_is_still_a_429(): void
    {
        $response = $this->handler()->onAuthenticationFailure(new Request(), new AuthenticationException('wrapped', 0, new LoginThrottledException(60)));

        self::assertSame('60', $response->headers->get('Retry-After'));
    }

    public function test_every_other_failure_is_left_to_the_inner_handler(): void
    {
        $response = $this->handler()->onAuthenticationFailure(new Request(), new BadCredentialsException());

        self::assertSame(401, $response->getStatusCode());
        self::assertSame('inner', $response->getContent());
    }

    private function handler(): LoginFailureHandler
    {
        return new LoginFailureHandler(new class implements AuthenticationFailureHandlerInterface {
            public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
            {
                return new Response('inner', 401);
            }
        });
    }
}
