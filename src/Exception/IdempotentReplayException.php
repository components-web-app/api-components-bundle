<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Exception;

use Cwa\ApiBundle\Helper\Idempotency\StoredIdempotencyKey;

final class IdempotentReplayException extends \RuntimeException
{
    public function __construct(public readonly StoredIdempotencyKey $first)
    {
        parent::__construct('This request was already made with this idempotency key.');
    }
}
