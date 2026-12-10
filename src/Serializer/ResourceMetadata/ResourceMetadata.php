<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Serializer\ResourceMetadata;

use Silverback\ApiComponentsBundle\Metadata\PageDataMetadata;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\ConstraintViolationListInterface;

/**
 * @internal
 */
class ResourceMetadata implements ResourceMetadataInterface
{
    // for page data
    #[Groups('cwa_resource:metadata')]
    private ?PageDataMetadata $pageDataMetadata = null;

    // for component position
    #[Groups('cwa_resource:metadata')]
    private ?string $staticComponent = null;

    // for component position
    #[Groups('cwa_resource:metadata')]
    private ?string $pageDataPath = null;

    // for component position
    #[Groups('cwa_resource:metadata')]
    private ?bool $isDynamicPosition = null;

    #[Groups('cwa_resource:metadata')]
    private ?ResourceCollectionMetadata $collection = null;

    #[Groups('cwa_resource:metadata')]
    private ?bool $persisted = null;

    #[Groups('cwa_resource:metadata')]
    private ?ResourcePublishableMetadata $publishable = null;

    #[Groups('cwa_resource:metadata')]
    private ?ConstraintViolationListInterface $violations;

    #[Groups('cwa_resource:metadata')]
    private ?array $mediaObjects = null;

    #[Groups('cwa_resource:metadata')]
    private ?array $mercureSubscribeTopics = null;

    #[Groups('cwa_resource:metadata')]
    private ?string $effectiveLiveAt = null;

    #[Groups('cwa_resource:metadata')]
    private ?string $effectiveLiveUntil = null;

    #[Groups('cwa_resource:metadata')]
    private ?array $lastWrite = null;

    #[Groups('cwa_resource:metadata')]
    private ?int $pageDataCount = null;

    #[Groups('cwa_resource:metadata')]
    private ?int $version = null;

    public function getResourceMetadata(): ?ResourceMetadataInterface
    {
        return $this;
    }

    public function getPageDataMetadata(): ?PageDataMetadata
    {
        return $this->pageDataMetadata;
    }

    public function setPageDataMetadata(PageDataMetadata $pageDataMetadata): void
    {
        $this->pageDataMetadata = $pageDataMetadata;
    }

    public function getStaticComponent(): ?string
    {
        return $this->staticComponent;
    }

    public function setStaticComponent(string $staticComponentIri): void
    {
        $this->staticComponent = $staticComponentIri;
    }

    public function getPageDataPath(): ?string
    {
        return $this->pageDataPath;
    }

    public function setPageDataPath(?string $pageDataPath): void
    {
        $this->pageDataPath = $pageDataPath;
    }

    public function getIsDynamicPosition(): ?bool
    {
        return $this->isDynamicPosition;
    }

    public function setIsDynamicPosition(?bool $isDynamicPosition): void
    {
        $this->isDynamicPosition = $isDynamicPosition;
    }

    public function getCollection(): ?ResourceCollectionMetadata
    {
        return $this->collection;
    }

    public function setCollection(ResourceCollectionMetadata $collection): void
    {
        $this->collection = $collection;
    }

    public function getEffectiveLiveAt(): ?string
    {
        return $this->effectiveLiveAt;
    }

    public function setEffectiveLiveAt(?string $effectiveLiveAt): void
    {
        $this->effectiveLiveAt = $effectiveLiveAt;
    }

    public function getEffectiveLiveUntil(): ?string
    {
        return $this->effectiveLiveUntil;
    }

    public function setEffectiveLiveUntil(?string $effectiveLiveUntil): void
    {
        $this->effectiveLiveUntil = $effectiveLiveUntil;
    }

    public function getPersisted(): ?bool
    {
        return $this->persisted;
    }

    public function setPersisted(?bool $persisted): void
    {
        $this->persisted = $persisted;
    }

    public function getPublishable(): ?ResourcePublishableMetadata
    {
        return $this->publishable;
    }

    public function setPublishable(bool $published, ?string $publishedAt = null, ?int $locationCount = null): void
    {
        if ($this->publishable) {
            $this->publishable->published = $published;
            $this->publishable->publishedAt = $publishedAt;
            if (null !== $locationCount) {
                $this->publishable->locationCount = $locationCount;
            }

            return;
        }
        $this->publishable = new ResourcePublishableMetadata($published, $publishedAt, $locationCount);
    }

    public function getViolations(): ?ConstraintViolationListInterface
    {
        return $this->violations;
    }

    public function setViolations(?ConstraintViolationListInterface $violations): void
    {
        $this->violations = $violations;
    }

    public function getMediaObjects(): ?array
    {
        return $this->mediaObjects;
    }

    public function setMediaObjects(array $mediaObjects): void
    {
        $this->mediaObjects = $mediaObjects;
    }

    public function getMercureSubscribeTopics(): ?array
    {
        return $this->mercureSubscribeTopics;
    }

    public function setMercureSubscribeTopics(?array $mercureSubscribeTopics): void
    {
        $this->mercureSubscribeTopics = $mercureSubscribeTopics;
    }

    public function getLastWrite(): ?array
    {
        return $this->lastWrite;
    }

    public function setLastWrite(?array $lastWrite): void
    {
        $this->lastWrite = $lastWrite;
    }

    public function getPageDataCount(): ?int
    {
        return $this->pageDataCount;
    }

    public function setPageDataCount(?int $pageDataCount): void
    {
        $this->pageDataCount = $pageDataCount;
    }

    public function getVersion(): ?int
    {
        return $this->version;
    }

    public function setVersion(?int $version): void
    {
        $this->version = $version;
    }
}
