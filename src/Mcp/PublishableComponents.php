<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Mcp;

use Cwa\ApiBundle\Entity\Core\AbstractComponent;
use Cwa\ApiBundle\Entity\Core\Page;
use Cwa\ApiBundle\Helper\Publishable\PublishableStatusChecker;
use Symfony\Component\PropertyAccess\PropertyAccess;

final readonly class PublishableComponents
{
    public function __construct(private PublishableStatusChecker $statusChecker)
    {
    }

    /**
     * @param object|class-string $component
     */
    public function isPublishable(object|string $component): bool
    {
        return $this->statusChecker->getAttributeReader()->isConfigured($component);
    }

    /**
     * @param object|class-string $component
     */
    public function assertWritesDrafts(object|string $component): void
    {
        if (!$this->statusChecker->isGranted($component)) {
            throw new ToolRefusedException('You may not edit drafts of this component, so the change would be public at once.', 403);
        }
    }

    public function assertMayEditDrafts(): void
    {
        if (!$this->statusChecker->isGranted(Page::class)) {
            throw new ToolRefusedException('You may not edit drafts on this site.', 403);
        }
    }

    public function assertNotScheduled(object $component): void
    {
        $draft = null === $this->related($component, $this->statusChecker->getAttributeReader()->getConfiguration($component)->associationName) ? $this->draftVersion($component) : $component;
        $isScheduled = null === $draft
            ? $this->statusChecker->hasPublicationDate($component) && !$this->statusChecker->isActivePublishedAt($component)
            : $this->statusChecker->hasPublicationDate($draft);

        if ($isScheduled) {
            throw new ToolRefusedException('This component is scheduled to be published, so the change would become public without an admin publishing it.', 409);
        }
    }

    public function draftToPublish(AbstractComponent $component): ?AbstractComponent
    {
        if (!$this->isPublishable($component)) {
            return null;
        }
        if (null !== $this->publishedVersion($component)) {
            return $component;
        }
        $draft = $this->draftVersion($component);
        if ($draft instanceof AbstractComponent) {
            return $draft;
        }

        return $this->statusChecker->isActivePublishedAt($component) ? null : $component;
    }

    public function publishedVersion(AbstractComponent $component): ?AbstractComponent
    {
        $published = $this->isPublishable($component) ? $this->related($component, $this->statusChecker->getAttributeReader()->getConfiguration($component)->associationName) : null;

        return $published instanceof AbstractComponent ? $published : null;
    }

    /**
     * @param class-string<AbstractComponent> $class
     */
    public function publicationField(string $class): string
    {
        return $this->statusChecker->getAttributeReader()->getConfiguration($class)->fieldName;
    }

    private function draftVersion(object $component): ?object
    {
        return $this->related($component, $this->statusChecker->getAttributeReader()->getConfiguration($component)->reverseAssociationName);
    }

    private function related(object $resource, string $association): ?object
    {
        $related = PropertyAccess::createPropertyAccessor()->getValue($resource, $association);

        return \is_object($related) ? $related : null;
    }
}
