<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Silverback\ApiComponentsBundle\Entity\Core\Page;
use Silverback\ApiComponentsBundle\Entity\Core\Route;
use Silverback\ApiComponentsBundle\Entity\Utility\IdTrait;

#[ApiResource(operations: [
    new Get(security: "is_granted('ROLE_USER')"),
    new Post(security: "is_granted('ROLE_USER')"),
    new Post(uriTemplate: '/public_dummy_relation_holders', name: 'public_dummy_relation_holder_post'),
    new Patch(security: "is_granted('ROLE_USER')"),
])]
#[ORM\Entity]
class DummyRelationHolder
{
    use IdTrait;

    #[ORM\Column(nullable: true)]
    public ?string $name = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    public ?User $user = null;

    #[ApiProperty(writableLink: false)]
    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    public ?User $linkOnlyUser = null;

    #[ApiProperty(writableLink: true)]
    #[ORM\ManyToOne(targetEntity: User::class, cascade: ['persist'])]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    public ?User $embeddableUser = null;

    /**
     * @var Collection<int, User>
     */
    #[ApiProperty(writableLink: true)]
    #[ORM\ManyToMany(targetEntity: User::class, cascade: ['persist'])]
    private Collection $embeddableUsers;

    #[ApiProperty(writableLink: true)]
    #[ORM\ManyToOne(targetEntity: self::class, cascade: ['persist'])]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    public ?self $embeddable = null;

    #[ORM\ManyToOne(targetEntity: Page::class)]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    public ?Page $page = null;

    #[ORM\ManyToOne(targetEntity: Route::class)]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    public ?Route $route = null;

    public function __construct()
    {
        $this->embeddableUsers = new ArrayCollection();
    }

    /**
     * @return Collection<int, User>
     */
    public function getEmbeddableUsers(): Collection
    {
        return $this->embeddableUsers;
    }

    public function addEmbeddableUser(User $user): void
    {
        if (!$this->embeddableUsers->contains($user)) {
            $this->embeddableUsers->add($user);
        }
    }

    public function removeEmbeddableUser(User $user): void
    {
        $this->embeddableUsers->removeElement($user);
    }
}
