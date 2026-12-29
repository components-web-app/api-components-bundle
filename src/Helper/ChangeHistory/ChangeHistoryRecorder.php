<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Helper\ChangeHistory;

use Cwa\ApiBundle\ApiPlatform\Metadata\Resource\ContentWriteSecurityResourceMetadataCollectionFactory;
use Cwa\ApiBundle\AttributeReader\PublishableAttributeReader;
use Cwa\ApiBundle\Entity\Core\ComponentGroup;
use Cwa\ApiBundle\Entity\Core\ComponentPosition;
use Cwa\ApiBundle\Entity\Core\Route;
use Cwa\ApiBundle\Entity\User\AbstractUser;
use Cwa\ApiBundle\EventListener\Console\FixtureLoadListener;
use Cwa\ApiBundle\Helper\Uploadable\UploadableFileManager;
use Cwa\ApiBundle\Security\AssistantAttributes;
use Cwa\ApiBundle\Utility\PublicationDate;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\UnitOfWork;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\PropertyAccess\PropertyAccess;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * @phpstan-type Author array{userId: ?string, username: ?string, agentId: ?string, agentName: ?string, contributors?: list<array{id: string, username: ?string}>}
 * @phpstan-type Change array{resourceIri: string, resourceClass: string, kind: string, resourceId?: ?string, newDraft?: true, label: ?string, before: ?array<string, mixed>, after: ?array<string, mixed>, restoredFrom?: array{id: string, createdAt: string, version?: string}}
 */
final class ChangeHistoryRecorder implements ResetInterface
{
    public const string CREATE = 'create';
    public const string UPDATE = 'update';
    public const string PUBLISH = 'publish';
    public const string SCHEDULE = 'schedule';
    public const string MOVE = 'move';
    public const string BIN = 'bin';
    public const string UNBIN = 'unbin';
    public const string REORDER = 'reorder';
    public const string DELETE = 'delete';
    public const string RESTORE = 'restore';
    public const string POSITIONS = 'componentPositions';

    /**
     * @var \WeakMap<EntityManagerInterface, list<Change>>
     */
    private \WeakMap $pending;
    private int $separate = 0;

    /**
     * @var array{iri: string, restoredFrom: array{id: string, createdAt: string, version?: string}, label: ?string, isRecorded: bool}|null
     */
    private ?array $restoring = null;

    public function __construct(
        private readonly Snapshots $snapshots,
        private readonly ChangeHistoryWriter $writer,
        private readonly PublishableAttributeReader $publishableAttributeReader,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly RequestStack $requestStack,
        private readonly RequestedDeletions $requestedDeletions,
        private readonly UploadableFileManager $uploadableFileManager,
        private readonly ?FixtureLoadListener $fixtureLoad = null,
    ) {
        $this->reset();
    }

    /**
     * @template T
     *
     * @param \Closure(): T $write
     *
     * @return T
     */
    public function recordSeparately(\Closure $write): mixed
    {
        ++$this->separate;
        try {
            return $write();
        } finally {
            --$this->separate;
        }
    }

    /**
     * @param array{id: string, createdAt: string, version?: string} $restoredFrom
     */
    public function recordRestore(object $resource, string $iri, array $restoredFrom, ?string $label, \Closure $write): mixed
    {
        $this->restoring = ['iri' => $iri, 'restoredFrom' => $restoredFrom, 'label' => $label, 'isRecorded' => false];
        try {
            $result = $this->recordSeparately($write);
            if (false !== $result && !$this->isRestoreRecorded()) {
                $this->writer->write([['resourceIri' => $iri, 'resourceId' => $this->snapshots->id($resource), 'resourceClass' => $this->snapshots->className($resource), 'kind' => self::RESTORE, 'label' => $label ?? $this->snapshots->label($resource), 'before' => [], 'after' => [], 'restoredFrom' => $restoredFrom]], $this->author(), false);
            }

            return $result;
        } finally {
            $this->restoring = null;
        }
    }

    private function isRestoreRecorded(): bool
    {
        return true === ($this->restoring['isRecorded'] ?? null);
    }

    public function onFlush(OnFlushEventArgs $eventArgs): void
    {
        $entityManager = $eventArgs->getObjectManager();
        unset($this->pending[$entityManager]);
        if ($this->fixtureLoad?->isLoadingFixtures()) {
            return;
        }
        $unitOfWork = $entityManager->getUnitOfWork();
        $changes = [];
        $inserted = array_filter($unitOfWork->getScheduledEntityInsertions(), self::isContent(...));
        foreach ($inserted as $entity) {
            $change = $this->inserted($unitOfWork, $entity, $inserted);
            if (null !== $change) {
                $changes[] = $change;
            }
        }
        $reordered = [];
        foreach (array_filter($unitOfWork->getScheduledEntityUpdates(), self::isContent(...)) as $entity) {
            $changeSet = array_filter($unitOfWork->getEntityChangeSet($entity), \is_array(...));
            if ($entity instanceof ComponentPosition && !isset($changeSet['componentGroup']) && isset($changeSet['sortValue']) && null !== $entity->componentGroup) {
                $reordered[spl_object_id($entity->componentGroup)] = $entity->componentGroup;
            }
            $change = $this->updated($unitOfWork, $entity, $changeSet);
            if (null !== $change) {
                $changes[] = $change;
            }
        }
        foreach ($reordered as $group) {
            $change = $this->reordered($unitOfWork, $group);
            if (null !== $change) {
                $changes[] = $change;
            }
        }
        foreach (array_filter($unitOfWork->getScheduledEntityDeletions(), self::isContent(...)) as $entity) {
            $change = $this->isRequestedDeletion($entity) ? $this->change($entity, $this->snapshots->iri($entity), self::DELETE, null, null) : null;
            if (null !== $change) {
                $changes[] = $change;
            }
        }
        $this->pending[$entityManager] = null === $this->restoring ? $changes : array_map($this->asRestore(...), $changes);
    }

    /**
     * @param Change $change
     *
     * @return Change
     */
    private function asRestore(array $change): array
    {
        if (null === $this->restoring || $change['resourceIri'] !== $this->restoring['iri']) {
            return $change;
        }
        $this->restoring['isRecorded'] = true;

        return ['kind' => self::RESTORE, 'restoredFrom' => $this->restoring['restoredFrom'], 'label' => $this->restoring['label'] ?? $change['label']] + $change;
    }

    public function postFlush(PostFlushEventArgs $eventArgs): void
    {
        $entityManager = $eventArgs->getObjectManager();
        $changes = $this->pending[$entityManager] ?? [];
        unset($this->pending[$entityManager]);
        if ([] === $changes) {
            return;
        }
        $this->writer->write($changes, $this->author(), 0 === $this->separate);
    }

    public function reset(): void
    {
        $this->pending = new \WeakMap();
        $this->separate = 0;
        $this->restoring = null;
    }

    /**
     * @return Author
     */
    private function author(): array
    {
        $token = $this->tokenStorage->getToken();
        $user = $token?->getUser();
        $author = ['userId' => null, 'username' => null, 'agentId' => null, 'agentName' => null];
        if ($user instanceof AbstractUser) {
            $author['userId'] = null === $user->getId() ? null : (string) $user->getId();
            $author['username'] = $user->getUsername();
        } elseif (null !== $user) {
            $author['username'] = $user->getUserIdentifier();
        }
        if (null !== $token) {
            $connection = $token->hasAttribute(AssistantAttributes::CONNECTION) ? $token->getAttribute(AssistantAttributes::CONNECTION) : null;
            $clientName = $token->hasAttribute(AssistantAttributes::CLIENT_NAME) ? $token->getAttribute(AssistantAttributes::CLIENT_NAME) : null;
            $author['agentId'] = \is_string($connection) ? $connection : null;
            $author['agentName'] = \is_string($clientName) ? $clientName : null;
        }
        $contributors = $this->requestStack->getCurrentRequest()?->attributes->get(ContributorsClaim::REQUEST_ATTRIBUTE);
        if (\is_array($contributors) && [] !== $contributors) {
            $author['contributors'] = array_values($contributors);
        }

        return $author;
    }

    /**
     * @param array<object> $inserted
     *
     * @return Change|null
     */
    private function inserted(UnitOfWork $unitOfWork, object $entity, array $inserted): ?array
    {
        $published = $this->publishedVersion($unitOfWork, $entity);
        if (null !== $published) {
            $before = $this->snapshots->of($published);
            $after = $this->snapshots->of($entity);
            $files = $this->snapshots->files($this->snapshots->className($entity));
            $changed = array_keys(array_filter($after, fn (mixed $value, string $field): bool => !Snapshots::same($value, $before[$field] ?? null) && (!isset($files[$field]) || $this->uploadableFileManager->isFieldWritten($entity, $files[$field])), \ARRAY_FILTER_USE_BOTH));

            $kind = $this->publicationKind($entity, $this->publicationDate($entity));
            $before = array_intersect_key($before, array_flip($changed));
            $after = array_intersect_key($after, array_flip($changed));
            if (self::SCHEDULE === $kind) {
                $field = $this->publishableAttributeReader->getConfiguration($entity)->fieldName;
                $before[$field] = null;
                $after[$field] = Snapshots::value($this->publicationDate($entity));
            }

            $change = $this->change($published, $this->snapshots->iri($published), $kind, $before, $after);

            return null === $change ? null : ['newDraft' => true] + $change;
        }
        if ($this->isPartOfAnotherInsert($entity, $inserted)) {
            return null;
        }

        return $this->change($entity, $this->snapshots->iri($entity), self::CREATE, null, $this->snapshots->of($entity));
    }

    /**
     * @param array<string, array{mixed, mixed}> $changeSet
     *
     * @return Change|null
     */
    private function updated(UnitOfWork $unitOfWork, object $entity, array $changeSet): ?array
    {
        foreach ($this->snapshots->files($this->snapshots->className($entity)) as $file => $storage) {
            if (isset($changeSet[$storage]) && $this->uploadableFileManager->isFieldWritten($entity, $storage)) {
                $changeSet[$file] = $changeSet[$storage];
            }
        }
        $changed = array_values(array_intersect(array_keys($changeSet), $this->snapshots->properties($entity::class)));
        $kind = self::UPDATE;
        $date = [];
        if ($this->publishableAttributeReader->isConfigured($entity)) {
            $field = $this->publishableAttributeReader->getConfiguration($entity)->fieldName;
            if (isset($changeSet[$field]) && $changeSet[$field][1] instanceof \DateTimeInterface) {
                $kind = $this->publicationKind($entity, $changeSet[$field][1]);
                $date = self::SCHEDULE === $kind ? [$field => array_map(Snapshots::value(...), $changeSet[$field])] : [];
            }
        }
        if ($entity instanceof Route && (\array_key_exists('liveAt', $changeSet) || \array_key_exists('liveUntil', $changeSet))) {
            $kind = $this->routeKind($entity, $changeSet);
        }
        if ($entity instanceof ComponentPosition && isset($changeSet['componentGroup'])) {
            $kind = match (true) {
                !isset($changeSet['deletedAt']) => self::MOVE,
                $entity->isBinned() => self::BIN,
                default => self::UNBIN,
            };
        }
        if (self::UPDATE === $kind && [] === $changed) {
            return null;
        }
        $published = $this->publishedVersion($unitOfWork, $entity) ?? $entity;
        $original = array_map(static fn (array $values): mixed => $values[0], $changeSet);

        return $this->change($published, $this->snapshots->iri($published), $kind, $this->snapshots->of($entity, $original, $changed) + array_map(static fn (array $values): mixed => $values[0], $date), $this->snapshots->of($entity, null, $changed) + array_map(static fn (array $values): mixed => $values[1], $date));
    }

    /**
     * @return Change|null
     */
    private function reordered(UnitOfWork $unitOfWork, ComponentGroup $group): ?array
    {
        $before = [];
        $after = [];
        foreach ($group->componentPositions as $position) {
            if ($unitOfWork->isScheduledForInsert($position) || $unitOfWork->isScheduledForDelete($position) || isset($unitOfWork->getEntityChangeSet($position)['componentGroup'])) {
                continue;
            }
            $iri = $this->snapshots->iri($position);
            $changeSet = $unitOfWork->getEntityChangeSet($position);
            $before[] = [isset($changeSet['sortValue']) ? $changeSet['sortValue'][0] : $position->sortValue, $iri];
            $after[] = [$position->sortValue, $iri];
        }
        sort($before);
        sort($after);
        $before = array_column($before, 1);
        $after = array_column($after, 1);
        if ($before === $after) {
            return null;
        }

        return $this->change($group, $this->snapshots->iri($group), self::REORDER, [self::POSITIONS => $before], [self::POSITIONS => $after]);
    }

    /**
     * @param array<string, mixed>|null $before
     * @param array<string, mixed>|null $after
     *
     * @return Change|null
     */
    private function change(object $entity, ?string $iri, string $kind, ?array $before, ?array $after): ?array
    {
        if (null === $iri) {
            return null;
        }

        return ['resourceIri' => $iri, 'resourceId' => $this->snapshots->id($entity), 'resourceClass' => $entity::class, 'kind' => $kind, 'label' => $this->snapshots->label($entity), 'before' => $before, 'after' => $after];
    }

    private function publishedVersion(UnitOfWork $unitOfWork, object $entity): ?object
    {
        if (!$this->publishableAttributeReader->isConfigured($entity)) {
            return null;
        }
        $association = $this->publishableAttributeReader->getConfiguration($entity)->associationName;
        $published = $unitOfWork->getOriginalEntityData($entity)[$association] ?? null;
        if (!\is_object($published)) {
            $published = PropertyAccess::createPropertyAccessor()->getValue($entity, $association);
        }

        return \is_object($published) ? $published : null;
    }

    private function publicationDate(object $entity): ?\DateTimeInterface
    {
        $date = PropertyAccess::createPropertyAccessor()->getValue($entity, $this->publishableAttributeReader->getConfiguration($entity)->fieldName);

        return $date instanceof \DateTimeInterface ? $date : null;
    }

    /**
     * @param array<string, array{mixed, mixed}> $changeSet
     */
    private function routeKind(Route $route, array $changeSet): string
    {
        $isLiveAtChanged = \array_key_exists('liveAt', $changeSet);
        if ($isLiveAtChanged && self::SCHEDULE === $this->publicationKind($route, $route->getLiveAt())) {
            return self::SCHEDULE;
        }
        $liveAt = $isLiveAtChanged ? $changeSet['liveAt'][0] : $route->getLiveAt();
        $liveUntil = \array_key_exists('liveUntil', $changeSet) ? $changeSet['liveUntil'][0] : $route->getLiveUntil();
        $wasLive = PublicationDate::isWithin($liveAt instanceof \DateTimeInterface ? $liveAt : null, $liveUntil instanceof \DateTimeInterface ? $liveUntil : null);

        return PublicationDate::isWithin($route->getLiveAt(), $route->getLiveUntil()) && ($isLiveAtChanged || !$wasLive) ? self::PUBLISH : self::UPDATE;
    }

    private function publicationKind(object $entity, ?\DateTimeInterface $date): string
    {
        if (null === $date) {
            return self::UPDATE;
        }

        return $date > new \DateTimeImmutable() ? self::SCHEDULE : self::PUBLISH;
    }

    /**
     * @param array<object> $inserted
     */
    private function isPartOfAnotherInsert(object $entity, array $inserted): bool
    {
        $owners = match (true) {
            $entity instanceof Route => [$entity->getPage(), $entity->getPageData()],
            $entity instanceof ComponentPosition => [$entity->component, $entity->componentGroup],
            $entity instanceof ComponentGroup => [...$entity->pages, ...$entity->layouts, ...$entity->components],
            default => [],
        };
        foreach ($owners as $owner) {
            if (\is_object($owner) && \in_array($owner, $inserted, true)) {
                return true;
            }
        }

        return false;
    }

    private function isRequestedDeletion(object $entity): bool
    {
        if ($this->requestedDeletions->isRequested($entity)) {
            return true;
        }
        $request = $this->requestStack->getCurrentRequest();

        return $request instanceof Request && Request::METHOD_DELETE === $request->getMethod() && $request->attributes->get('data') === $entity;
    }

    private static function isContent(object $entity): bool
    {
        return ContentWriteSecurityResourceMetadataCollectionFactory::isContent($entity::class);
    }
}
