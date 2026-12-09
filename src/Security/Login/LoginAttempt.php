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

final readonly class LoginAttempt
{
    public function __construct(
        public string $key,
        public bool $accepted,
        public int $retryAfter,
        public ?\DateTimeImmutable $windowStart,
    ) {
    }
}
