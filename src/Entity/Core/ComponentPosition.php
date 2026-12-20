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

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Post;
use ApiPlatform\OpenApi\Model\Operation;
use Cwa\ApiBundle\Annotation as Cwa;
use Cwa\ApiBundle\DataProcessor\StateProcessor\ComponentPositionBinStateProcessor;
use Cwa\ApiBundle\Entity\Utility\IdTrait;
use Cwa\ApiBundle\Entity\Utility\TimestampedTrait;
use Cwa\ApiBundle\Repository\Core\ComponentPositionRepository;
use Cwa\ApiBundle\Validator\Constraints as AcbAssert;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * @author Daniel West <daniel@silverback.is>
 */
#[ORM\Entity(repositoryClass: ComponentPositionRepository::class)]
#[ORM\Table(name: 'component_position')]
#[ORM\Index(name: 'component_position_deleted_at', columns: ['deleted_at'])]
#[Cwa\Timestamped]
#[ApiResource(mercure: true, order: ['sortValue' => 'ASC', 'id' => 'ASC'])]
#[ApiResource(operations: [
    new Post(
        uriTemplate: '/component_positions/{id}/bin',
        status: 200,
        openapi: new Operation(summary: 'Puts a component placement in the bin.'),
        description: 'Puts a component placement in the bin.',
        input: false,
        read: true,
        validate: false,
        processor: ComponentPositionBinStateProcessor::class,
        extraProperties: [ComponentPositionBinStateProcessor::OPERATION_EXTRA_PROPERTY => ComponentPositionBinStateProcessor::BIN],
    ),
    new Post(
        uriTemplate: '/component_positions/{id}/restore',
        status: 200,
        openapi: new Operation(summary: 'Puts a component placement back where it was before it went in the bin.'),
        description: 'Puts a component placement back where it was before it went in the bin.',
        input: false,
        read: true,
        validate: false,
        processor: ComponentPositionBinStateProcessor::class,
        extraProperties: [ComponentPositionBinStateProcessor::OPERATION_EXTRA_PROPERTY => ComponentPositionBinStateProcessor::RESTORE],
    ),
])]
#[AcbAssert\ComponentPosition]
#[Assert\Expression(
    '!(this.component == null & this.pageDataProperty == null)',
    message: 'Please specify either a component or both pageDataProperty and pageDataClass.',
)]
#[Assert\Expression(
    '!(this.pageDataProperty != null & this.pageDataClass == null) && !(this.pageDataProperty == null & this.pageDataClass != null)',
    message: 'pageDataProperty and pageDataClass must both be set or both be null.',
)]
class ComponentPosition
{
    use IdTrait;
    use TimestampedTrait;

    #[ORM\ManyToOne(targetEntity: ComponentGroup::class, inversedBy: 'componentPositions')]
    #[ORM\JoinColumn(name: 'component_group_id', onDelete: 'CASCADE', nullable: true)]
    #[Assert\NotNull]
    #[Groups(['ComponentPosition:read', 'ComponentPosition:write', 'AbstractComponent:cwa_resource:write'])]
    public ?ComponentGroup $componentGroup = null;

    #[ORM\ManyToOne(targetEntity: AbstractComponent::class, inversedBy: 'componentPositions')]
    #[ORM\JoinColumn(name: 'component_id', onDelete: 'SET NULL', nullable: true)]
    #[Groups(['ComponentPosition:read', 'ComponentPosition:write', 'Route:manifest:read'])]
    public ?AbstractComponent $component = null;

    #[ORM\Column(name: 'page_data_property', nullable: true)]
    #[Groups(['ComponentPosition:read:role_cms_admin', 'ComponentPosition:read:draft', 'ComponentPosition:write'])]
    #[Assert\Length(max: 255)]
    public ?string $pageDataProperty = null;

    #[ORM\Column(name: 'page_data_class', nullable: true)]
    #[Groups(['ComponentPosition:read:role_cms_admin', 'ComponentPosition:read:draft', 'ComponentPosition:write'])]
    #[Assert\Length(max: 255)]
    public ?string $pageDataClass = null;

    #[ORM\Column(name: 'sort_value', type: 'integer')]
    #[Groups(['ComponentPosition:read'])]
    public ?int $sortValue = null;

    #[ApiProperty(readable: false)]
    #[Groups(['ComponentPosition:write', 'AbstractComponent:cwa_resource:write'])]
    public ?string $after = null;

    #[ApiProperty(readable: false)]
    #[Groups(['ComponentPosition:write', 'AbstractComponent:cwa_resource:write'])]
    public ?string $before = null;

    #[ApiProperty(readable: false, writable: false)]
    #[ORM\Column(name: 'deleted_at', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $deletedAt = null;

    #[ApiProperty(readable: false, writable: false)]
    #[ORM\ManyToOne(targetEntity: ComponentGroup::class)]
    #[ORM\JoinColumn(name: 'deleted_from_id', onDelete: 'SET NULL', nullable: true)]
    private ?ComponentGroup $deletedFrom = null;

    private bool $sortValueSent = false;

    #[ApiProperty(readable: false, writable: false)]
    public function isBinned(): bool
    {
        return null !== $this->deletedAt;
    }

    public function getDeletedAt(): ?\DateTimeImmutable
    {
        return null === $this->deletedAt ? null : new \DateTimeImmutable($this->deletedAt->format('Y-m-d H:i:s'), new \DateTimeZone('UTC'));
    }

    public function getDeletedFrom(): ?ComponentGroup
    {
        return $this->deletedFrom;
    }

    public function bin(\DateTimeImmutable $now): void
    {
        $this->deletedAt = $now->setTimezone(new \DateTimeZone('UTC'));
        $this->deletedFrom = $this->componentGroup;
        $this->componentGroup = null;
    }

    public function takeOutOfBin(ComponentGroup $componentGroup): void
    {
        $this->deletedAt = null;
        $this->deletedFrom = null;
        $this->componentGroup = $componentGroup;
    }

    public function markSortValueSent(): void
    {
        $this->sortValueSent = true;
    }

    public function wasSortValueSent(): bool
    {
        return $this->sortValueSent;
    }

    public function setComponentGroup(ComponentGroup $componentGroup): self
    {
        $this->componentGroup = $componentGroup;

        return $this;
    }

    public function setComponent(AbstractComponent $component): self
    {
        $this->component = $component;

        return $this;
    }

    public function setSortValue(int $sortValue): self
    {
        $this->sortValue = $sortValue;

        return $this;
    }

    public function getPageDataProperty(): ?string
    {
        return $this->pageDataProperty;
    }

    public function setPageDataProperty(?string $pageDataProperty): self
    {
        $this->pageDataProperty = $pageDataProperty;

        return $this;
    }
}
