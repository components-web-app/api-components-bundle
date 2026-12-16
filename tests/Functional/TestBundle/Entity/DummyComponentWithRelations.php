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
use Cwa\ApiBundle\Annotation as Cwa;
use Cwa\ApiBundle\Entity\Core\AbstractComponent;
use Cwa\ApiBundle\Entity\Utility\PublishableTrait;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

#[Cwa\Publishable]
#[ApiResource]
#[ORM\Entity]
class DummyComponentWithRelations extends AbstractComponent
{
    use PublishableTrait;

    #[ORM\ManyToOne(targetEntity: AbstractComponent::class)]
    public ?AbstractComponent $photo = null;

    /** @var Collection<int, AbstractComponent> */
    #[ORM\ManyToMany(targetEntity: AbstractComponent::class)]
    public Collection $photos;

    #[ORM\ManyToOne(targetEntity: self::class, inversedBy: 'sides')]
    public ?self $main = null;

    /** @var Collection<int, self> */
    #[ORM\OneToMany(targetEntity: self::class, mappedBy: 'main')]
    public Collection $sides;

    public function __construct()
    {
        parent::__construct();
        $this->photos = new ArrayCollection();
        $this->sides = new ArrayCollection();
    }

    public function hold(string $relation, AbstractComponent $component): void
    {
        match (true) {
            'photo' === $relation => $this->photo = $component,
            'photos' === $relation => $this->photos->add($component),
            $component instanceof self => $component->main = $this,
        };
    }
}
