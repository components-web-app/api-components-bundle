<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Entity\TwoFactor;

use Cwa\ApiBundle\Entity\User\AbstractUser;
use Cwa\ApiBundle\Repository\TwoFactor\TwoFactorRecoveryCodeRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * @internal
 */
#[ORM\Entity(repositoryClass: TwoFactorRecoveryCodeRepository::class)]
#[ORM\Table(name: 'two_factor_recovery_code')]
class TwoFactorRecoveryCode implements TwoFactorEntityInterface
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(length: 64)]
        public private(set) string $hash,
        #[ORM\ManyToOne(targetEntity: AbstractUser::class)]
        #[ORM\JoinColumn(name: 'user_id', nullable: false, onDelete: 'CASCADE')]
        public private(set) AbstractUser $user,
        #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
        public private(set) \DateTimeImmutable $createdAt,
    ) {
    }
}
