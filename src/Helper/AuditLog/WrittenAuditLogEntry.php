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

final readonly class WrittenAuditLogEntry
{
    public function __construct(
        public string $id,
        public \DateTimeImmutable $createdAt,
        public AuditLogRecord $record,
        public bool $inTransaction,
    ) {
    }
}
