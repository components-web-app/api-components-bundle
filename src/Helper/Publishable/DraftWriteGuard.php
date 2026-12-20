<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Helper\Publishable;

use Cwa\ApiBundle\Entity\Core\AbstractComponent;
use Cwa\ApiBundle\Entity\Core\ComponentGroup;
use Cwa\ApiBundle\Entity\Core\ComponentPosition;
use Cwa\ApiBundle\Exception\PublishPermissionRequiredException;
use Cwa\ApiBundle\Utility\ClassMetadataTrait;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\HttpFoundation\Request;

final class DraftWriteGuard
{
    use ClassMetadataTrait;

    public const string PUBLISH_REQUIRED = 'This change would show on the live site at once, so it needs the permission to publish.';
    public const string PUBLICATION_DATE = 'Publishing, scheduling or unpublishing needs the permission to publish.';
    public const string PUBLISHED_WRITE = 'Writing to the published version needs the permission to publish.';
    public const string DELETE_PUBLISHED = 'Deleting published or scheduled content needs the permission to publish.';
    public const string NEW_DRAFT_ONLY = 'Without the permission to publish, a component can only be added to a group as a new draft.';
    public const string EMPTY_GROUP_ONLY = 'Without the permission to publish, a new component group must be empty.';
    public const string OTHER_POSITION = 'Without the permission to publish, a component cannot take the place of another one.';
    public const string OTHER_GROUP = 'Without the permission to publish, a component cannot take over a group it does not own.';
    public const string SCHEDULED = 'This is scheduled to be published, so changing it needs the permission to publish.';
    public const array REASONS = [
        self::PUBLISH_REQUIRED => 'publish_permission_live_change',
        self::PUBLICATION_DATE => 'publish_permission_publish',
        self::PUBLISHED_WRITE => 'publish_permission_published_version',
        self::DELETE_PUBLISHED => 'publish_permission_delete',
        self::NEW_DRAFT_ONLY => 'publish_permission_new_draft_only',
        self::EMPTY_GROUP_ONLY => 'publish_permission_empty_group',
        self::OTHER_POSITION => 'publish_permission_other_position',
        self::OTHER_GROUP => 'publish_permission_other_group',
        self::SCHEDULED => 'publish_permission_scheduled',
    ];

    public function __construct(private readonly PublishableStatusChecker $checker, ManagerRegistry $registry)
    {
        $this->initRegistry($registry);
    }

    public function assertMayChangePublicationDate(string $class, ?object $object, mixed $value): void
    {
        if ($this->checker->isPublishGranted($class) || !self::changes($value, null === $object ? null : $this->checker->getPublicationDate($object))) {
            return;
        }

        throw self::refusal(self::PUBLICATION_DATE);
    }

    public function assertMayWrite(object $data, string $method, ?Request $request): void
    {
        if ($this->checker->getAttributeReader()->isConfigured($data)) {
            $this->assertMayWriteDraft($data, $method, $request);

            return;
        }
        if (Request::METHOD_POST !== $method || $this->checker->isPublishGranted($data)) {
            return;
        }
        if ($data instanceof ComponentPosition && !$this->holdsNewDraft($data)) {
            throw self::refusal(self::NEW_DRAFT_ONLY);
        }
        if ($data instanceof ComponentGroup && !$data->componentPositions->isEmpty()) {
            throw self::refusal(self::EMPTY_GROUP_ONLY);
        }
    }

    private function assertMayWriteDraft(object $data, string $method, ?Request $request): void
    {
        if ($this->checker->isPublishGranted($data)) {
            return;
        }
        if (null !== $request && $this->checker->isRequestForPublished($request)) {
            throw self::refusal(self::PUBLISHED_WRITE);
        }
        if (Request::METHOD_DELETE === $method) {
            if ($this->checker->hasPublicationDate($data)) {
                throw self::refusal(self::DELETE_PUBLISHED);
            }

            return;
        }
        if ($this->checker->hasPublicationDate($data) && !$this->checker->isActivePublishedAt($data)) {
            throw self::refusal(self::SCHEDULED);
        }
        if (!$data instanceof AbstractComponent) {
            return;
        }
        $entityManager = $this->getEntityManager($data);
        $unitOfWork = $entityManager->getUnitOfWork();
        $family = array_filter([$data, $this->publishedVersion($data)]);
        $isNewDraft = $this->isNewDraft($data);
        foreach ($data->componentPositionsWithBinned() as $position) {
            if (!$entityManager->contains($position)) {
                if (!$isNewDraft) {
                    throw self::refusal(self::NEW_DRAFT_ONLY);
                }
                continue;
            }
            if (!$unitOfWork->isScheduledForInsert($position) && !\in_array($unitOfWork->getOriginalEntityData($position)['component'] ?? null, $family, true)) {
                throw self::refusal(self::OTHER_POSITION);
            }
        }
        foreach ($data->getComponentGroups() as $group) {
            if ($entityManager->contains($group) && !$unitOfWork->isScheduledForInsert($group) && !array_any($family, static fn (AbstractComponent $owner): bool => $group->components->contains($owner))) {
                throw self::refusal(self::OTHER_GROUP);
            }
        }
    }

    private function publishedVersion(AbstractComponent $component): ?AbstractComponent
    {
        $published = $this->getClassMetadata($component)->getFieldValue($component, $this->checker->getAttributeReader()->getConfiguration($component)->associationName);

        return $published instanceof AbstractComponent ? $published : null;
    }

    private static function refusal(string $message): PublishPermissionRequiredException
    {
        return new PublishPermissionRequiredException(self::REASONS[$message], $message);
    }

    private function holdsNewDraft(ComponentPosition $position): bool
    {
        return null === $position->pageDataProperty
            && null !== $position->component
            && $this->checker->getAttributeReader()->isConfigured($position->component)
            && $this->isNewDraft($position->component);
    }

    private function isNewDraft(object $component): bool
    {
        $associationName = $this->checker->getAttributeReader()->getConfiguration($component)->associationName;

        return !$this->checker->hasPublicationDate($component)
            && null === $this->getClassMetadata($component)->getFieldValue($component, $associationName);
    }

    private static function changes(mixed $value, ?\DateTimeInterface $current): bool
    {
        if (null === $value || null === $current) {
            return $value !== $current;
        }
        if (!\is_string($value)) {
            return true;
        }
        try {
            return new \DateTimeImmutable($value)->getTimestamp() !== $current->getTimestamp();
        } catch (\Exception) {
            return true;
        }
    }
}
