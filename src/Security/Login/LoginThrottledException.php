<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Security\Login;

use Symfony\Component\Security\Core\Exception\TooManyLoginAttemptsAuthenticationException;

final class LoginThrottledException extends TooManyLoginAttemptsAuthenticationException
{
    public function __construct(public readonly int $retryAfter)
    {
        parent::__construct((int) ceil($retryAfter / 60));
    }
}
