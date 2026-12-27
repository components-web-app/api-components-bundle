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

use ApiPlatform\Metadata\Exception\ExceptionInterface;
use ApiPlatform\Metadata\IriConverterInterface;
use Cwa\ApiBundle\Action\ChangeHistory\ChangeHistoryRouteLoader;
use Cwa\ApiBundle\Entity\User\AbstractUser;
use Cwa\ApiBundle\Helper\Publishable\PublishableStatusChecker;
use Cwa\ApiBundle\Repository\ChangeHistory\ChangeHistoryContributorRepository;
use Cwa\ApiBundle\Repository\ChangeHistory\ChangeHistoryEntryRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final readonly class ChangeHistoryReader implements ChangeHistoryReaderInterface
{
    public const int PER_PAGE = 30;
    public const int VERSION_PAGE = 50;
    public const int MAX_VERSIONS_READ = 1000;
    public const array RESTORABLE = [ChangeHistoryRecorder::CREATE, ChangeHistoryRecorder::UPDATE, ChangeHistoryRecorder::PUBLISH, ChangeHistoryRecorder::SCHEDULE, ChangeHistoryRecorder::MOVE, ChangeHistoryRecorder::UNBIN, ChangeHistoryRecorder::REORDER, ChangeHistoryRecorder::RESTORE];
    public const array KINDS = [...self::RESTORABLE, ChangeHistoryRecorder::BIN, ChangeHistoryRecorder::DELETE];

    /**
     * @param class-string<AbstractUser> $userClass
     */
    public function __construct(
        private ChangeHistoryEntryRepository $repository,
        private ChangeHistoryContributorRepository $contributors,
        private ManagerRegistry $registry,
        private IriConverterInterface $iriConverter,
        private UrlGeneratorInterface $urlGenerator,
        private string $userClass,
        private FieldAccess $fieldAccess,
        private PublishableStatusChecker $publishableStatusChecker,
    ) {
    }

    /**
     * @return array{totalItems: int, entries: list<array<string, mixed>>}
     */
    public function list(?string $resource, ?string $userIri, ?string $kind, int $page, ?string $q = null, ?\DateTimeImmutable $after = null, ?\DateTimeImmutable $before = null): array
    {
        $denied = $this->deniedClasses();
        $resourceId = null === $resource ? null : $this->resourceId($resource);
        $userId = null;
        if (null !== $userIri) {
            $userId = $this->userId($userIri);
            if (null === $userId) {
                return ['totalItems' => 0, 'entries' => []];
            }
        }
        [$total, $rows] = $this->repository->findPage(new ChangeHistoryFilters($denied, $resource, $resourceId, $kind, $userId, $q, $after, $before), ($page - 1) * self::PER_PAGE, self::PER_PAGE);
        $missing = $this->missing($rows);
        $contributors = $this->contributors->findByEntries(array_map(static fn (array $row): string => (string) $row['id'], $rows));

        return ['totalItems' => $total, 'entries' => array_map(fn (array $row): array => $this->entry($row, false, $missing, $contributors), $rows)];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(string $id, bool $unfiltered = false): ?array
    {
        $row = $this->repository->findRow($id);
        if (null === $row || !$this->isClassGranted((string) $row['resourceClass'])) {
            return null;
        }

        return $this->entry($row, $unfiltered, $this->missing([$row]), $this->contributors->findByEntries([(string) $row['id']]));
    }

    /**
     * @return array<string, mixed>|null
     */
    public function latest(string $iri): ?array
    {
        $row = $this->repository->findLatest($iri);

        return null === $row ? null : $this->entry($row, false, $this->missing([$row]), $this->contributors->findByEntries([(string) $row['id']]));
    }

    /**
     * @param list<string> $fields
     *
     * @return array<string, mixed>
     */
    public function versionAt(string $iri, ?string $resourceId, int $sequence, string $id, array $fields, bool $includesEntry = true): array
    {
        $state = [];
        $this->fold($state, $iri, $resourceId, $sequence, $id, true, $fields, $includesEntry);
        $this->fold($state, $iri, $resourceId, $sequence, $id, false, $fields, false);

        return $state;
    }

    /**
     * @param array<string, mixed> $state
     * @param list<string>         $fields
     */
    private function fold(array &$state, string $iri, ?string $resourceId, int $sequence, string $id, bool $isEarlier, array $fields, bool $includesId): void
    {
        $read = 0;
        while ($read < self::MAX_VERSIONS_READ && [] !== array_diff($fields, array_keys($state))) {
            $rows = $this->repository->findVersions($iri, $resourceId, $sequence, $id, $isEarlier, $includesId, self::VERSION_PAGE);
            foreach ($rows as $row) {
                foreach ($row['values'] as $field => $value) {
                    if (\is_string($field) && !\array_key_exists($field, $state)) {
                        $state[$field] = $value;
                    }
                }
                $sequence = $row['sequence'];
                $id = $row['id'];
            }
            $includesId = false;
            $read += \count($rows);
            if (\count($rows) < self::VERSION_PAGE) {
                return;
            }
        }
    }

    /**
     * @return list<string>
     */
    private function deniedClasses(): array
    {
        return array_values(array_filter($this->repository->resourceClasses(), fn (string $class): bool => !$this->isClassGranted($class)));
    }

    private function isClassGranted(string $class): bool
    {
        return class_exists($class) && $this->publishableStatusChecker->isGranted($class);
    }

    /**
     * @param array<string, mixed>                                         $row
     * @param array<string, true>                                          $missing
     * @param array<string, list<array{user: ?string, username: ?string}>> $contributors
     *
     * @return array<string, mixed>
     */
    private function entry(array $row, bool $unfiltered, array $missing, array $contributors): array
    {
        $userId = $row['user'];
        $agentId = $row['agentId'];
        $before = $row['before'];
        $after = $row['after'];
        $kind = $row['kind'];
        $withheld = $this->fieldAccess->denied((string) $row['resourceClass'], array_values(array_unique([...array_keys($before ?? []), ...array_keys($after ?? [])])));
        if (!$unfiltered && [] !== $withheld) {
            $before = null === $before ? null : array_diff_key($before, array_flip($withheld));
            $after = null === $after ? null : array_diff_key($after, array_flip($withheld));
        }

        $entry = [
            '@id' => $this->urlGenerator->generate(ChangeHistoryRouteLoader::ENTRY, ['id' => strtolower((string) $row['id'])]),
            'id' => strtolower((string) $row['id']),
            'resource' => $row['resourceIri'],
            'resourceType' => substr(strrchr('\\' . $row['resourceClass'], '\\'), 1),
            'kind' => $kind,
            'label' => $row['label'],
            'user' => match (true) {
                null === $userId && null === $row['username'] => null,
                default => ['@id' => null === $userId ? null : $this->userIri((string) $userId), 'username' => $row['username']],
            },
            'agent' => match (true) {
                null === $agentId => null,
                default => ['id' => $agentId, 'name' => $row['agentName']],
            },
            'contributors' => array_map(fn (array $contributor): array => ['@id' => null === $contributor['user'] ? null : $this->userIri($contributor['user']), 'username' => $contributor['username']], $contributors[strtolower((string) $row['id'])] ?? []),
            'changeCount' => (int) $row['changeCount'],
            'createdAt' => $row['createdAt']->format(\DATE_ATOM),
            'modifiedAt' => $row['modifiedAt']->format(\DATE_ATOM),
            'before' => self::object($before),
            'after' => self::object($after),
            'restoredFrom' => $row['restoredFrom'],
            'canRestore' => \in_array($kind, self::RESTORABLE, true) && !isset($missing[$row['resourceClass'] . ' ' . strtolower((string) $row['resourceId'])]),
        ];

        return $unfiltered ? $entry + ['withheld' => $withheld, 'sequence' => (int) $row['sequence'], 'resourceId' => $row['resourceId']] : $entry;
    }

    /**
     * @param array<string, mixed>|null $values
     *
     * @return array<string, mixed>|\stdClass|null
     */
    private static function object(?array $values): array|\stdClass|null
    {
        return [] === $values ? new \stdClass() : $values;
    }

    private function userIri(string $id): ?string
    {
        $entityManager = $this->registry->getManagerForClass($this->userClass);
        if (!$entityManager instanceof EntityManagerInterface) {
            return null;
        }
        try {
            return $this->iriConverter->getIriFromResource($entityManager->getReference($this->userClass, Uuid::fromString($id)));
        } catch (ExceptionInterface) {
            return null;
        }
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return array<string, true>
     */
    private function missing(array $rows): array
    {
        $ids = [];
        foreach ($rows as $row) {
            if (null !== $row['resourceId']) {
                $ids[(string) $row['resourceClass']][strtolower((string) $row['resourceId'])] = true;
            }
        }
        $missing = [];
        foreach ($ids as $class => $classIds) {
            $entityManager = class_exists($class) ? $this->registry->getManagerForClass($class) : null;
            if (!$entityManager instanceof EntityManagerInterface || $entityManager->getMetadataFactory()->isTransient($class)) {
                continue;
            }
            $identifier = $entityManager->getClassMetadata($class)->getIdentifierFieldNames();
            if (1 !== \count($identifier)) {
                continue;
            }
            $found = $entityManager->createQueryBuilder()
                ->select(\sprintf('entity.%s', $identifier[0]))
                ->from($class, 'entity')
                ->where(\sprintf('entity.%s IN (:ids)', $identifier[0]))
                ->setParameter('ids', array_keys($classIds))
                ->getQuery()
                ->getSingleColumnResult();
            foreach (array_diff_key($classIds, array_flip(array_map(static fn (mixed $id): string => strtolower((string) $id), $found))) as $id => $true) {
                $missing[$class . ' ' . $id] = true;
            }
        }

        return $missing;
    }

    private function resourceId(string $iri): ?string
    {
        try {
            $resource = $this->iriConverter->getResourceFromIri($iri, ['fetch_data' => false]);
        } catch (ExceptionInterface) {
            return null;
        }
        $entityManager = $this->registry->getManagerForClass($resource::class);
        if (!$entityManager instanceof EntityManagerInterface || $entityManager->getMetadataFactory()->isTransient($resource::class)) {
            return null;
        }
        $identifier = $entityManager->getClassMetadata($resource::class)->getIdentifierValues($resource);
        $id = 1 === \count($identifier) ? reset($identifier) : null;

        return \is_scalar($id) || $id instanceof \Stringable ? strtolower((string) $id) : null;
    }

    private function userId(string $iri): ?string
    {
        try {
            $user = $this->iriConverter->getResourceFromIri($iri, ['fetch_data' => false]);
        } catch (ExceptionInterface) {
            return null;
        }

        return $user instanceof AbstractUser && null !== $user->getId() ? (string) $user->getId() : null;
    }
}
