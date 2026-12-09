<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Mcp;

use Silverback\ApiComponentsBundle\Entity\Core\AbstractComponent;
use Silverback\ApiComponentsBundle\Helper\Publishable\PublishableStatusChecker;
use Symfony\Component\PropertyAccess\PropertyAccess;

final readonly class PublishableComponents
{
    public function __construct(private PublishableStatusChecker $statusChecker)
    {
    }

    /**
     * @param AbstractComponent|class-string<AbstractComponent> $component
     */
    public function isPublishable(AbstractComponent|string $component): bool
    {
        return $this->statusChecker->getAttributeReader()->isConfigured($component);
    }

    /**
     * @param AbstractComponent|class-string<AbstractComponent> $component
     */
    public function assertWritesDrafts(AbstractComponent|string $component): void
    {
        if (!$this->statusChecker->isGranted($component)) {
            throw new ToolRefusedException('You may not edit drafts of this component, so the change would be public at once.', 403);
        }
    }

    public function assertNotScheduled(AbstractComponent $component): void
    {
        $draft = null === $this->publishedVersion($component) ? $this->draftVersion($component) : $component;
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
        if (null !== $draft) {
            return $draft;
        }

        return $this->statusChecker->isActivePublishedAt($component) ? null : $component;
    }

    public function publishedVersion(AbstractComponent $component): ?AbstractComponent
    {
        return $this->isPublishable($component) ? $this->read($component, $this->statusChecker->getAttributeReader()->getConfiguration($component)->associationName) : null;
    }

    /**
     * @param class-string<AbstractComponent> $class
     */
    public function publicationField(string $class): string
    {
        return $this->statusChecker->getAttributeReader()->getConfiguration($class)->fieldName;
    }

    private function draftVersion(AbstractComponent $component): ?AbstractComponent
    {
        return $this->read($component, $this->statusChecker->getAttributeReader()->getConfiguration($component)->reverseAssociationName);
    }

    private function read(AbstractComponent $component, string $association): ?AbstractComponent
    {
        return PropertyAccess::createPropertyAccessor()->getValue($component, $association);
    }
}
