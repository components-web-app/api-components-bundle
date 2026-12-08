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
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Silverback\ApiComponentsBundle\Annotation as Silverback;
use Silverback\ApiComponentsBundle\DataProvider\StateProvider\ComponentGroupStateProvider;
use Silverback\ApiComponentsBundle\Entity\Utility\IdTrait;
use Silverback\ApiComponentsBundle\Entity\Utility\TimestampedTrait;
use Silverback\ApiComponentsBundle\Validator\Constraints as AcbAssert;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * @author Daniel West <daniel@silverback.is>
 *
 * @internal
 *
 * @description This is an internal class because we will detect when it is orphaned from known locations and delete it automatically
 */
#[ORM\Entity]
#[ORM\Table(name: 'component_group')]
#[Silverback\Timestamped]
#[ApiResource(
    requirements: ['id' => '(?!.+/order$).+'],
    normalizationContext: ['groups' => ['ComponentGroup:read']],
    denormalizationContext: ['groups' => ['ComponentGroup:write']],
    mercure: true,
    provider: ComponentGroupStateProvider::class
)]
#[UniqueEntity(fields: ['reference'], message: 'There is already a ComponentGroup resource with that reference.')]
class ComponentGroup
{
    use IdTrait;
    use TimestampedTrait;

    #[ORM\Column(unique: true)]
    #[Groups(['ComponentGroup:read', 'ComponentGroup:write'])]
    #[Assert\NotBlank(message: 'The reference cannot be blank.')]
    #[Assert\Length(max: 255)]
    public ?string $reference = null;

    #[ORM\Column]
    #[Assert\NotBlank(message: 'The location cannot be blank.')]
    #[Groups(['ComponentGroup:read', 'ComponentGroup:write'])]
    #[Assert\Length(max: 255)]
    public ?string $location = null;

    #[ORM\ManyToMany(targetEntity: Layout::class, mappedBy: 'componentGroups')]
    #[Groups(['ComponentGroup:read', 'ComponentGroup:write'])]
    public Collection $layouts;

    #[ORM\ManyToMany(targetEntity: Page::class, mappedBy: 'componentGroups')]
    #[Groups(['ComponentGroup:read', 'ComponentGroup:write'])]
    public Collection $pages;

    #[ORM\ManyToMany(targetEntity: AbstractComponent::class, mappedBy: 'componentGroups')]
    #[Groups(['ComponentGroup:read', 'ComponentGroup:write'])]
    #[AcbAssert\AcyclicComponentGroupOwners]
    public Collection $components;

    #[ORM\OneToMany(targetEntity: ComponentPosition::class, mappedBy: 'componentGroup', orphanRemoval: true)]
    #[ORM\OrderBy(['sortValue' => 'ASC', 'id' => 'ASC'])]
    #[Groups(['ComponentGroup:read', 'ComponentGroup:write', 'Route:manifest:read'])]
    public Collection $componentPositions;

    #[ORM\Column(name: 'allowed_components', type: 'json', nullable: true)]
    #[Groups(['ComponentGroup:read', 'ComponentGroup:write', 'Layout:read', 'Page:read'])]
    public ?array $allowedComponents = null;

    /**
     * @var array<string, array{ui?: list<string|null>, styles?: list<string>}>|null
     */
    #[ORM\Column(name: 'allowed_component_ui', type: 'json', nullable: true)]
    #[Groups(['ComponentGroup:read', 'ComponentGroup:write', 'Layout:read', 'Page:read'])]
    #[AcbAssert\AllowedComponentUi]
    public ?array $allowedComponentUi = null;

    #[ORM\Column(name: 'max_components', type: 'integer', nullable: true)]
    #[Groups(['ComponentGroup:read', 'ComponentGroup:write', 'Layout:read', 'Page:read'])]
    #[Assert\Positive]
    #[Assert\LessThanOrEqual(2147483647)]
    public ?int $maxComponents = null;

    public function __construct()
    {
        $this->layouts = new ArrayCollection();
        $this->pages = new ArrayCollection();
        $this->components = new ArrayCollection();
        $this->componentPositions = new ArrayCollection();
    }

    public function setReference(string $reference): self
    {
        $this->reference = $reference;

        return $this;
    }

    public function setLocation(string $location): self
    {
        $this->location = $location;

        return $this;
    }

    public function setLayouts(iterable $layouts): self
    {
        $this->layouts = new ArrayCollection();
        foreach ($layouts as $layout) {
            $this->addLayout($layout);
        }

        return $this;
    }

    public function addLayout(Layout $layout): self
    {
        if (!$this->layouts->contains($layout)) {
            $this->layouts->add($layout);
            $layout->addComponentGroup($this);
        }

        return $this;
    }

    public function setPages(iterable $pages): self
    {
        $this->pages = new ArrayCollection();
        foreach ($pages as $page) {
            $this->addPage($page);
        }

        return $this;
    }

    public function addPage(Page $page): self
    {
        if (!$this->pages->contains($page)) {
            $this->pages->add($page);
            $page->addComponentGroup($this);
        }

        return $this;
    }

    public function setComponents(iterable $components): self
    {
        $this->components = new ArrayCollection();
        foreach ($components as $component) {
            $this->addComponent($component);
        }

        return $this;
    }

    public function addComponent(AbstractComponent $component): self
    {
        if (!$this->components->contains($component)) {
            $this->components->add($component);
            $component->addComponentGroup($this);
        }

        return $this;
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
        if (!$this->componentPositions->contains($componentPosition)) {
            $this->componentPositions->add($componentPosition);
        }

        return $this;
    }

    public function setAllowedComponents(?iterable $allowedComponents): self
    {
        if (!$allowedComponents) {
            $this->allowedComponents = null;

            return $this;
        }
        $this->allowedComponents = [];
        foreach ($allowedComponents as $componentIri) {
            $this->addAllowedComponent($componentIri);
        }

        return $this;
    }

    public function addAllowedComponent(string $allowedComponent): self
    {
        if (null === $this->allowedComponents) {
            $this->allowedComponents = [];
        }
        $this->allowedComponents[] = $allowedComponent;

        return $this;
    }

    public function setAllowedComponentUi(?array $allowedComponentUi): self
    {
        $this->allowedComponentUi = $allowedComponentUi ?: null;

        return $this;
    }
}
