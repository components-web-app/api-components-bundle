<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Security;

final readonly class Attempt
{
    public function __construct(
        public AttemptPolicy $policy,
        public string $key,
        public int $remaining,
        public ?\DateTimeImmutable $windowStart,
    ) {
    }
}
