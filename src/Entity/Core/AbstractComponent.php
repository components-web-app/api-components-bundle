<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Entity\Core;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use Cwa\ApiBundle\Entity\Utility\CollaborationStatesTrait;
use Cwa\ApiBundle\Entity\Utility\IdTrait;
use Cwa\ApiBundle\Entity\Utility\UiTrait;
use Cwa\ApiBundle\Entity\Utility\VersionedInterface;
use Cwa\ApiBundle\Entity\Utility\VersionedTrait;
use Cwa\ApiBundle\Validator\Constraints as AcbAssert;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;

/**
 * We must define this as an API resource, otherwise when serializing and the relation is to this class,
 * API Platform does not know that it will be a resource and will make it an object, not an IRI.
 *
 * @author Daniel West <daniel@silverback.is>
 */
#[ORM\Entity]
#[ORM\Table(name: 'abstract_component')]
#[ORM\InheritanceType('JOINED')]
#[ORM\DiscriminatorColumn(name: 'dtype', type: 'string', length: 255)]
#[ApiResource(openapi: false)]
#[Get]
#[AcbAssert\ComponentUiAllowedInGroups]
abstract class AbstractComponent implements ComponentInterface, VersionedInterface
{
    use CollaborationStatesTrait;
    use IdTrait;
    use UiTrait;
    use VersionedTrait;

    #[ORM\ManyToMany(targetEntity: ComponentGroup::class, inversedBy: 'components')]
    #[ORM\JoinColumn(onDelete: 'CASCADE')]
    #[ORM\InverseJoinColumn(onDelete: 'CASCADE')]
    #[Groups(['Route:manifest:read'])]
    private Collection $componentGroups;

    #[ORM\OneToMany(targetEntity: ComponentPosition::class, mappedBy: 'component', cascade: ['persist'])]
    #[AcbAssert\AddedComponentPositions]
    private Collection $componentPositions;

    public function __construct()
    {
        $this->componentGroups = new ArrayCollection();
        $this->initComponentGroups();
        $this->componentPositions = new ArrayCollection();
    }

    public function getComponentPositions()
    {
        $listed = $this->componentPositions->filter(static fn (ComponentPosition $position): bool => !$position->isBinned());

        return $listed->count() === $this->componentPositions->count() ? $this->componentPositions : new ArrayCollection(array_values($listed->toArray()));
    }

    /**
     * @return Collection<int, ComponentPosition>
     */
    public function componentPositionsWithBinned(): Collection
    {
        return $this->componentPositions;
    }

    public function setComponentPositions(iterable $componentPositions): self
    {
        $this->componentPositions = new ArrayCollection();
        foreach ($componentPositions as $componentPosition) {
            $this->addComponentPosition($componentPosition);
        }

        return $this;
    }

    public function addComponentPosition(ComponentPosition $componentPosition): self
    {
        $componentPosition->setComponent($this);
        $this->componentPositions->add($componentPosition);

        return $this;
    }
}
