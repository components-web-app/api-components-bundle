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

final readonly class AuditLogRecord
{
    /**
     * @param array{list<string>, list<string>}|null $roles
     */
    public function __construct(
        public string $event,
        public string $outcome = AuditLog::SUCCESS,
        public ?string $reason = null,
        public ?string $actorId = null,
        public ?string $actorUsername = null,
        public ?string $assistantId = null,
        public ?string $assistantName = null,
        public ?string $targetIri = null,
        public ?string $targetType = null,
        public ?string $clientAddress = null,
        public ?string $userAgent = null,
        public ?string $attemptFingerprint = null,
        public ?string $targetLabel = null,
        public string $source = AuditLog::SOURCE_ANONYMOUS,
        public ?array $roles = null,
        public ?string $impersonatorId = null,
        public ?string $impersonatorUsername = null,
    ) {
    }
}
