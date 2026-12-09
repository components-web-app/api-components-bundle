<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Mcp\SignIn\Entity;

use Doctrine\ORM\Mapping as ORM;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Entity\Utility\IdTrait;

/**
 * @internal
 */
#[ORM\Entity]
#[ORM\Table(name: 'assistant_connection')]
class AssistantConnection implements SignInEntityInterface
{
    use IdTrait;

    #[ORM\Column(name: 'last_used_at', type: 'datetime_immutable', nullable: true)]
    public private(set) ?\DateTimeImmutable $lastUsedAt = null;

    #[ORM\Column(name: 'live_changes', options: ['default' => false])]
    public bool $liveChanges = false;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: AbstractUser::class)]
        #[ORM\JoinColumn(name: 'user_id', nullable: false, onDelete: 'CASCADE')]
        public private(set) AbstractUser $user,
        #[ORM\Column(name: 'client_name', length: 100)]
        public private(set) string $clientName,
        #[ORM\Column(name: 'client_host', length: 255)]
        public private(set) string $clientHost,
        #[ORM\Column(name: 'redirect_host', length: 255)]
        public private(set) string $redirectHost,
        #[ORM\Column(name: 'redirect_uri', length: 1000)]
        public private(set) string $redirectUri,
        #[ORM\Column(length: 255)]
        public private(set) string $resource,
        #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
        public private(set) \DateTimeImmutable $createdAt,
    ) {
    }
}
