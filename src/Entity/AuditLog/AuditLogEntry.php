<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Entity\AuditLog;

use Doctrine\ORM\Mapping as ORM;
use Silverback\ApiComponentsBundle\Repository\AuditLog\AuditLogEntryRepository;

#[ORM\Entity(repositoryClass: AuditLogEntryRepository::class)]
#[ORM\Table(name: 'audit_log_entry')]
#[ORM\Index(name: 'audit_log_sequence', columns: ['sequence'])]
#[ORM\Index(name: 'audit_log_created', columns: ['created_at'])]
#[ORM\Index(name: 'audit_log_actor', columns: ['actor_id', 'sequence'])]
#[ORM\Index(name: 'audit_log_target', columns: ['target_iri', 'sequence'])]
#[ORM\Index(name: 'audit_log_event', columns: ['event', 'sequence'])]
#[ORM\Index(name: 'audit_log_outcome', columns: ['outcome', 'sequence'])]
class AuditLogEntry
{
    #[ORM\Id]
    #[ORM\Column(length: 36)]
    public string $id = '';

    #[ORM\Column(type: 'bigint')]
    public int $sequence = 0;

    #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
    public \DateTimeImmutable $createdAt;

    #[ORM\Column(length: 64)]
    public string $event = '';

    #[ORM\Column(length: 16)]
    public string $outcome = '';

    #[ORM\Column(length: 64, nullable: true)]
    public ?string $reason = null;

    #[ORM\Column(name: 'actor_id', length: 36, nullable: true)]
    public ?string $actorId = null;

    #[ORM\Column(name: 'actor_username', length: 255, nullable: true)]
    public ?string $actorUsername = null;

    #[ORM\Column(name: 'assistant_id', length: 36, nullable: true)]
    public ?string $assistantId = null;

    #[ORM\Column(name: 'assistant_name', length: 100, nullable: true)]
    public ?string $assistantName = null;

    #[ORM\Column(name: 'target_iri', length: 500, nullable: true)]
    public ?string $targetIri = null;

    #[ORM\Column(name: 'target_type', length: 100, nullable: true)]
    public ?string $targetType = null;

    #[ORM\Column(name: 'client_address', length: 45, nullable: true)]
    public ?string $clientAddress = null;

    #[ORM\Column(name: 'user_agent', length: 255, nullable: true)]
    public ?string $userAgent = null;

    #[ORM\Column(name: 'attempt_fingerprint', length: 64, nullable: true)]
    public ?string $attemptFingerprint = null;

    #[ORM\Column(name: 'target_label', length: 255, nullable: true)]
    public ?string $targetLabel = null;

    #[ORM\Column(length: 16)]
    public string $source = '';

    #[ORM\Column(name: 'impersonator_id', length: 36, nullable: true)]
    public ?string $impersonatorId = null;

    #[ORM\Column(name: 'impersonator_username', length: 255, nullable: true)]
    public ?string $impersonatorUsername = null;
}
