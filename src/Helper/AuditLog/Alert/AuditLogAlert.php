<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Helper\AuditLog\Alert;

final readonly class AuditLogAlert
{
    /**
     * @param list<string> $roles
     */
    public function __construct(
        public string $rule,
        public int $windowMinutes,
        public ?string $subjectKind = null,
        public ?int $count = null,
        public array $roles = [],
    ) {
    }
}
