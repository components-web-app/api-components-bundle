<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\ChangeHistory\Entity;

use Cwa\ApiBundle\Entity\User\AbstractUser;
use Cwa\ApiBundle\Entity\Utility\IdTrait;
use Cwa\ApiBundle\Repository\ChangeHistory\ChangeHistoryContributorRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * @internal
 */
#[ORM\Entity(repositoryClass: ChangeHistoryContributorRepository::class)]
#[ORM\Table(name: 'change_history_contributor')]
#[ORM\UniqueConstraint(name: 'change_history_contributor_user', columns: ['entry_id', 'user_id'])]
class ChangeHistoryContributor
{
    use IdTrait;

    #[ORM\ManyToOne(targetEntity: ChangeHistoryEntry::class)]
    #[ORM\JoinColumn(name: 'entry_id', nullable: false, onDelete: 'CASCADE')]
    public ChangeHistoryEntry $entry;

    #[ORM\ManyToOne(targetEntity: AbstractUser::class)]
    #[ORM\JoinColumn(name: 'user_id', nullable: true, onDelete: 'SET NULL')]
    public ?AbstractUser $user = null;

    #[ORM\Column(length: 255, nullable: true)]
    public ?string $username = null;
}
