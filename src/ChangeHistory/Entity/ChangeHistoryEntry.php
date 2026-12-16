<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\ChangeHistory\Entity;

use Doctrine\ORM\Mapping as ORM;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Entity\Utility\IdTrait;
use Silverback\ApiComponentsBundle\Repository\ChangeHistory\ChangeHistoryEntryRepository;

/**
 * @internal
 */
#[ORM\Entity(repositoryClass: ChangeHistoryEntryRepository::class)]
#[ORM\Table(name: 'change_history_entry')]
#[ORM\Index(name: 'change_history_resource', columns: ['resource_iri', 'sequence'])]
#[ORM\Index(name: 'change_history_sequence', columns: ['sequence'])]
#[ORM\Index(name: 'change_history_resource_class', columns: ['resource_class'])]
#[ORM\Index(name: 'change_history_modified', columns: ['modified_at'])]
class ChangeHistoryEntry
{
    use IdTrait;

    #[ORM\Column(name: 'resource_iri', length: 500)]
    public string $resourceIri = '';

    #[ORM\Column(name: 'resource_id', length: 255, nullable: true)]
    public ?string $resourceId = null;

    #[ORM\Column(name: 'resource_class', length: 255)]
    public string $resourceClass = '';

    #[ORM\Column(length: 20)]
    public string $kind = '';

    #[ORM\Column(length: 255, nullable: true)]
    public ?string $label = null;

    #[ORM\Column(length: 255, nullable: true)]
    public ?string $username = null;

    #[ORM\ManyToOne(targetEntity: AbstractUser::class)]
    #[ORM\JoinColumn(name: 'user_id', nullable: true, onDelete: 'SET NULL')]
    public ?AbstractUser $user = null;

    #[ORM\Column(name: 'agent_id', length: 36, nullable: true)]
    public ?string $agentId = null;

    #[ORM\Column(name: 'agent_name', length: 100, nullable: true)]
    public ?string $agentName = null;

    #[ORM\Column(name: 'before_data', type: 'json', nullable: true)]
    public ?array $before = null;

    #[ORM\Column(name: 'after_data', type: 'json', nullable: true)]
    public ?array $after = null;

    #[ORM\Column(name: 'restored_from', type: 'json', nullable: true)]
    public ?array $restoredFrom = null;

    #[ORM\Column(name: 'change_count', options: ['default' => 1])]
    public int $changeCount = 1;

    #[ORM\Column(type: 'bigint')]
    public int $sequence = 0;

    #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
    public \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'modified_at', type: 'datetime_immutable')]
    public \DateTimeImmutable $modifiedAt;
}
