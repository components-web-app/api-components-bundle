<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Mcp\SignIn\Entity;

use Cwa\ApiBundle\Entity\User\AbstractUser;
use Cwa\ApiBundle\Entity\Utility\IdTrait;
use Doctrine\ORM\Mapping as ORM;

/**
 * @internal
 */
#[ORM\Entity]
#[ORM\Table(name: 'assistant_allowed_host')]
#[ORM\UniqueConstraint(name: 'assistant_allowed_host_user_host', columns: ['user_id', 'host'])]
class AssistantAllowedHost implements SignInEntityInterface
{
    use IdTrait;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: AbstractUser::class)]
        #[ORM\JoinColumn(name: 'user_id', nullable: false, onDelete: 'CASCADE')]
        public private(set) AbstractUser $user,
        #[ORM\Column(length: 255)]
        public private(set) string $host,
    ) {
    }
}
