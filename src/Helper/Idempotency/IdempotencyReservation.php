<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Helper\Idempotency;

final class IdempotencyReservation
{
    public private(set) bool $completed = false;
    public private(set) ?int $version = null;

    public function __construct(public readonly string $key, public readonly string $leaseToken)
    {
    }

    public function markCompleted(?int $version): void
    {
        $this->completed = true;
        $this->version = $version;
    }
}
