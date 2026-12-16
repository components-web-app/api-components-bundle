<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Entity\TwoFactor;

use Doctrine\ORM\Mapping as ORM;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Entity\Utility\IdTrait;
use Silverback\ApiComponentsBundle\Repository\TwoFactor\TwoFactorPasskeyRepository;

/**
 * @internal
 */
#[ORM\Entity(repositoryClass: TwoFactorPasskeyRepository::class)]
#[ORM\Table(name: 'two_factor_passkey')]
class TwoFactorPasskey implements TwoFactorEntityInterface
{
    use IdTrait;

    public const int NAME_MAX_LENGTH = 64;

    #[ORM\Column(name: 'last_used_at', type: 'datetime_immutable', nullable: true)]
    public ?\DateTimeImmutable $lastUsedAt = null;

    #[ORM\Column(name: 'last_challenge_at', type: 'bigint', nullable: true)]
    public int|string|null $lastChallengeAt = null;

    /**
     * @param list<string> $transports
     */
    public function __construct(
        #[ORM\ManyToOne(targetEntity: AbstractUser::class)]
        #[ORM\JoinColumn(name: 'user_id', nullable: false, onDelete: 'CASCADE')]
        public private(set) AbstractUser $user,
        #[ORM\Column(length: self::NAME_MAX_LENGTH)]
        public private(set) string $name,
        #[ORM\Column(name: 'credential_id', type: 'text')]
        public private(set) string $credentialId,
        #[ORM\Column(name: 'public_key', type: 'text')]
        public private(set) string $publicKey,
        #[ORM\Column(name: 'user_handle', length: 64)]
        public private(set) string $userHandle,
        #[ORM\Column(length: 36)]
        public private(set) string $aaguid,
        #[ORM\Column(type: 'json')]
        public private(set) array $transports,
        #[ORM\Column(name: 'sign_count', type: 'bigint')]
        public int|string $signCount,
        #[ORM\Column(name: 'backup_eligible', nullable: true)]
        public ?bool $backupEligible,
        #[ORM\Column(name: 'backup_status', nullable: true)]
        public ?bool $backupStatus,
        #[ORM\Column(name: 'uv_initialized', nullable: true)]
        public ?bool $uvInitialized,
        #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
        public private(set) \DateTimeImmutable $createdAt,
    ) {
    }
}
