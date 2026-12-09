<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\AuditLog\Action;

final class AuditLogQueryException extends \InvalidArgumentException
{
    public function __construct(public readonly string $parameter, string $detail)
    {
        parent::__construct($detail);
    }
}
