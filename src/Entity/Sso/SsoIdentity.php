<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Entity\Sso;

use Doctrine\ORM\Mapping as ORM;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Entity\Utility\IdTrait;
use Silverback\ApiComponentsBundle\Repository\Sso\SsoIdentityRepository;

/**
 * @internal
 */
#[ORM\Entity(repositoryClass: SsoIdentityRepository::class)]
#[ORM\Table(name: 'sso_identity')]
#[ORM\UniqueConstraint(name: 'sso_identity_subject', columns: ['provider', 'subject'])]
#[ORM\UniqueConstraint(name: 'sso_identity_user_provider', columns: ['user_id', 'provider'])]
class SsoIdentity implements SsoEntityInterface
{
    use IdTrait;

    #[ORM\Column(name: 'email_address', length: 255, nullable: true)]
    public ?string $emailAddress;

    #[ORM\Column(name: 'last_used_at', type: 'datetime_immutable', nullable: true)]
    public ?\DateTimeImmutable $lastUsedAt = null;

    #[ORM\Column(name: 'auto_linked', options: ['default' => false])]
    public bool $autoLinked = false;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: AbstractUser::class)]
        #[ORM\JoinColumn(name: 'user_id', nullable: false, onDelete: 'CASCADE')]
        public private(set) AbstractUser $user,
        #[ORM\Column(length: 32)]
        public private(set) string $provider,
        #[ORM\Column(length: 255)]
        public private(set) string $subject,
        ?string $emailAddress,
        #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
        public private(set) \DateTimeImmutable $createdAt,
    ) {
        $this->emailAddress = null === $emailAddress ? null : mb_substr($emailAddress, 0, 255);
    }
}
