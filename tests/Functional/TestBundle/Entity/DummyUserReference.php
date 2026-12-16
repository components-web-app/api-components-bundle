<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Functional\TestBundle\Entity;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Post;
use Cwa\ApiBundle\Entity\Utility\IdTrait;
use Doctrine\ORM\Mapping as ORM;

#[ApiResource(operations: [
    new Get(security: "is_granted('ROLE_ADMIN')"),
    new Post(security: "is_granted('ROLE_ADMIN')"),
])]
#[ORM\Entity]
class DummyUserReference
{
    use IdTrait;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?User $user = null;
}
