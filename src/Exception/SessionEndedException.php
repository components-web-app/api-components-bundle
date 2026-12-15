<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Exception;

use Lexik\Bundle\JWTAuthenticationBundle\Exception\InvalidTokenException;
use Lexik\Bundle\JWTAuthenticationBundle\Exception\JWTDecodeFailureException;
use Silverback\ApiComponentsBundle\Helper\Session\IdleTimeout;
use Silverback\ApiComponentsBundle\Helper\Session\SessionMaxAge;

final class SessionEndedException extends \RuntimeException
{
    public const array DETAILS = [
        IdleTimeout::REASON => 'Your session ended after a period of inactivity. Sign in again.',
        IdleTimeout::REVOKED_REASON => 'Your session has ended. Sign in again.',
        SessionMaxAge::REASON => 'Your session reached its maximum length. Sign in again.',
    ];

    private function __construct(public readonly string $reason, public readonly bool $recorded)
    {
        parent::__construct(self::DETAILS[$reason]);
    }

    public static function idle(): self
    {
        return new self(IdleTimeout::REASON, true);
    }

    public static function tooOld(): self
    {
        return new self(SessionMaxAge::REASON, true);
    }

    public static function revoked(bool $recorded = false): self
    {
        return new self(IdleTimeout::REVOKED_REASON, $recorded);
    }

    public function asInvalidToken(): InvalidTokenException
    {
        return new InvalidTokenException('Invalid JWT Token', 0, $this);
    }

    public function asDecodeFailure(): JWTDecodeFailureException
    {
        return new JWTDecodeFailureException(JWTDecodeFailureException::INVALID_TOKEN, 'Invalid JWT Token', $this);
    }

    public static function find(?\Throwable $exception): ?self
    {
        for (; null !== $exception; $exception = $exception->getPrevious()) {
            if ($exception instanceof self) {
                return $exception;
            }
        }

        return null;
    }
}
