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

use ApiPlatform\Doctrine\Orm\Filter\ExactFilter;
use ApiPlatform\Doctrine\Orm\Filter\IriFilter;
use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\QueryParameter;
use Cwa\ApiBundle\ApiPlatform\Metadata\Resource\ContentWriteSecurityResourceMetadataCollectionFactory;
use Cwa\ApiBundle\Doctrine\Extension\ORM\PublishableExtension;
use Cwa\ApiBundle\Entity\Utility\IdTrait;
use Cwa\ApiBundle\Entity\Utility\VersionedInterface;
use Cwa\ApiBundle\Entity\Utility\VersionedTrait;
use Cwa\ApiBundle\Repository\Core\CollaborationStateRepository;
use Cwa\ApiBundle\Validator\Constraints as AcbAssert;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Serializer\Attribute\Context;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: CollaborationStateRepository::class)]
#[ORM\Table(name: 'collaboration_state')]
#[ORM\UniqueConstraint(name: 'collaboration_state_component_field', columns: ['component_id', 'field'])]
#[ORM\UniqueConstraint(name: 'collaboration_state_page_data_field', columns: ['page_data_id', 'field'])]
#[UniqueEntity(fields: ['component', 'field'], message: self::COMPONENT_FIELD_TAKEN, errorPath: 'component')]
#[UniqueEntity(fields: ['pageData', 'field'], message: self::PAGE_DATA_FIELD_TAKEN, errorPath: 'pageData')]
#[Assert\Expression(
    '(this.getComponent() === null) !== (this.getPageData() === null)',
    message: 'A state belongs to either a component or a page data.',
)]
#[ApiResource(
    security: "is_granted('ROLE_CMS_ADMIN')",
    extraProperties: [ContentWriteSecurityResourceMetadataCollectionFactory::DRAFT_PERMISSION_EXTRA_PROPERTY => true],
)]
#[GetCollection(
    parameters: [
        'component' => new QueryParameter(filter: new IriFilter()),
        'pageData' => new QueryParameter(filter: new IriFilter()),
        'field' => new QueryParameter(filter: new ExactFilter()),
    ],
)]
#[Get]
#[Post]
#[Patch]
#[Delete]
class CollaborationState implements VersionedInterface
{
    use IdTrait;
    use VersionedTrait;

    public const int STATE_MAX_LENGTH = 8388608;
    public const string COMPONENT_FIELD_TAKEN = 'This component already has a state for this field.';
    public const string PAGE_DATA_FIELD_TAKEN = 'This page data already has a state for this field.';

    #[ORM\ManyToOne(targetEntity: AbstractComponent::class)]
    #[ORM\JoinColumn(name: 'component_id', nullable: true, onDelete: 'CASCADE')]
    #[ApiProperty(readableLink: false, writableLink: false)]
    #[Context(denormalizationContext: [PublishableExtension::EXACT_ITEM_CONTEXT_KEY => true])]
    private ?AbstractComponent $component = null;

    #[ORM\ManyToOne(targetEntity: AbstractPageData::class)]
    #[ORM\JoinColumn(name: 'page_data_id', nullable: true, onDelete: 'CASCADE')]
    #[ApiProperty(readableLink: false, writableLink: false)]
    private ?AbstractPageData $pageData = null;

    #[ORM\Column(nullable: true)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 255)]
    private ?string $field = null;

    #[ORM\Column(type: Types::TEXT, length: self::STATE_MAX_LENGTH, nullable: true)]
    #[Assert\NotBlank]
    #[Assert\Length(max: self::STATE_MAX_LENGTH)]
    private ?string $state = null;

    #[ORM\Column(nullable: true)]
    #[Assert\NotNull]
    #[Assert\Length(max: 255)]
    private ?string $htmlHash = null;

    #[ORM\Column(nullable: true)]
    #[Assert\NotNull]
    #[Assert\Range(min: 1, max: 2147483647)]
    #[AcbAssert\CurrentResourceVersion]
    private ?int $forVersion = null;

    private bool $savedWithContent = false;

    public function getComponent(): ?AbstractComponent
    {
        return $this->component;
    }

    public function setComponent(?AbstractComponent $component): static
    {
        $this->component = $component;

        return $this;
    }

    public function getPageData(): ?AbstractPageData
    {
        return $this->pageData;
    }

    public function setPageData(?AbstractPageData $pageData): static
    {
        $this->pageData = $pageData;

        return $this;
    }

    public function getField(): ?string
    {
        return $this->field;
    }

    public function setField(?string $field): static
    {
        $this->field = $field;

        return $this;
    }

    public function getState(): ?string
    {
        return $this->state;
    }

    public function setState(?string $state): static
    {
        $this->state = $state;

        return $this;
    }

    public function getHtmlHash(): ?string
    {
        return $this->htmlHash;
    }

    public function setHtmlHash(?string $htmlHash): static
    {
        $this->htmlHash = $htmlHash;

        return $this;
    }

    public function getForVersion(): ?int
    {
        return $this->forVersion;
    }

    public function setForVersion(?int $forVersion): static
    {
        $this->forVersion = $forVersion;

        return $this;
    }

    public function owner(): AbstractComponent|AbstractPageData|null
    {
        return $this->component ?? $this->pageData;
    }

    public function markSavedWithContent(): static
    {
        $this->savedWithContent = true;

        return $this;
    }

    public function savedWithContent(): bool
    {
        return $this->savedWithContent;
    }
}
