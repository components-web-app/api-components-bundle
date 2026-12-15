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

final readonly class AttemptPolicy
{
    public function __construct(
        public string $prefix,
        public int $limit,
        public int $windowSeconds,
        public string $reason,
        public string $message,
        public bool $failOpen = false,
        public bool $showsUntil = false,
    ) {
    }

    public function key(string $subject): string
    {
        return $this->prefix . $subject;
    }
}
