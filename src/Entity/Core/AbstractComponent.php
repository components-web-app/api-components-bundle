<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Entity\Core;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Silverback\ApiComponentsBundle\Entity\Utility\IdTrait;
use Silverback\ApiComponentsBundle\Entity\Utility\UiTrait;
use Silverback\ApiComponentsBundle\Entity\Utility\VersionedInterface;
use Silverback\ApiComponentsBundle\Entity\Utility\VersionedTrait;
use Silverback\ApiComponentsBundle\Validator\Constraints as AcbAssert;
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
