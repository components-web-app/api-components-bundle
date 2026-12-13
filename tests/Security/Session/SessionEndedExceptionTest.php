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

use Lexik\Bundle\JWTAuthenticationBundle\Exception\InvalidTokenException;
use Lexik\Bundle\JWTAuthenticationBundle\Exception\JWTDecodeFailureException;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Security\Session\IdleTimeout;
use Silverback\ApiComponentsBundle\Security\Session\SessionEndedException;
use Silverback\ApiComponentsBundle\Security\Session\SessionMaxAge;

final class SessionEndedExceptionTest extends TestCase
{
    public function test_an_idle_session_names_idle_timeout(): void
    {
        $ended = SessionEndedException::idle();

        self::assertSame([IdleTimeout::REASON, 'Your session ended after a period of inactivity. Sign in again.', true], [$ended->reason, $ended->getMessage(), $ended->recorded]);
    }

    public function test_a_revoked_session_names_session_revoked(): void
    {
        $ended = SessionEndedException::revoked();

        self::assertSame([IdleTimeout::REVOKED_REASON, 'Your session has ended. Sign in again.', false], [$ended->reason, $ended->getMessage(), $ended->recorded]);
    }

    public function test_a_revoked_session_already_recorded_says_so(): void
    {
        self::assertTrue(SessionEndedException::revoked(true)->recorded);
    }

    public function test_a_session_past_its_maximum_age_names_session_expired(): void
    {
        $ended = SessionEndedException::tooOld();

        self::assertSame([SessionMaxAge::REASON, 'session_expired', 'Your session reached its maximum length. Sign in again.', true], [$ended->reason, SessionMaxAge::REASON, $ended->getMessage(), $ended->recorded]);
    }

    public function test_it_is_an_invalid_token_for_the_authenticator(): void
    {
        $ended = SessionEndedException::idle();
        $exception = $ended->asInvalidToken();

        self::assertSame([InvalidTokenException::class, 'Invalid JWT Token', $ended], [$exception::class, $exception->getMessage(), $exception->getPrevious()]);
    }

    public function test_it_is_an_invalid_token_decode_failure_for_a_refresh(): void
    {
        $ended = SessionEndedException::revoked();
        $exception = $ended->asDecodeFailure();

        self::assertSame([JWTDecodeFailureException::INVALID_TOKEN, 'Invalid JWT Token', $ended], [$exception->getReason(), $exception->getMessage(), $exception->getPrevious()]);
    }

    public function test_it_is_found_anywhere_in_the_chain(): void
    {
        $ended = SessionEndedException::idle();

        self::assertSame($ended, SessionEndedException::find($ended));
        self::assertSame($ended, SessionEndedException::find(new InvalidTokenException('Invalid JWT Token', 0, $ended->asDecodeFailure())));
    }

    public function test_nothing_is_found_without_it(): void
    {
        self::assertNull(SessionEndedException::find(null));
        self::assertNull(SessionEndedException::find(new InvalidTokenException('Invalid JWT Token', 0, new \RuntimeException())));
    }
}
