<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Helper\AuditLog;

final readonly class AuditLogFilters
{
    public function __construct(
        public ?string $actorId = null,
        public ?string $event = null,
        public ?string $targetIri = null,
        public ?string $outcome = null,
        public ?\DateTimeImmutable $after = null,
        public ?\DateTimeImmutable $before = null,
    ) {
    }
}
