<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Helper\ChangeHistory;

use ApiPlatform\Metadata\Exception\ExceptionInterface;
use ApiPlatform\Metadata\IriConverterInterface;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Ramsey\Uuid\Uuid;
use Silverback\ApiComponentsBundle\Action\ChangeHistory\ChangeHistoryRouteLoader;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Helper\Publishable\PublishableStatusChecker;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Security\AssistantToken;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

final readonly class ChangeHistoryReader
{
    public const int PER_PAGE = 30;
    public const int VERSION_PAGE = 50;
    public const int MAX_VERSIONS_READ = 1000;
    public const array RESTORABLE = [ChangeHistoryRecorder::CREATE, ChangeHistoryRecorder::UPDATE, ChangeHistoryRecorder::PUBLISH, ChangeHistoryRecorder::SCHEDULE, ChangeHistoryRecorder::MOVE, ChangeHistoryRecorder::REORDER, ChangeHistoryRecorder::RESTORE];
    public const array KINDS = [...self::RESTORABLE, ChangeHistoryRecorder::DELETE];

    /**
     * @param class-string<AbstractUser> $userClass
     */
    public function __construct(
        private ChangeHistoryWriter $writer,
        private ManagerRegistry $registry,
        private IriConverterInterface $iriConverter,
        private UrlGeneratorInterface $urlGenerator,
        private string $userClass,
        private FieldAccess $fieldAccess,
        private PublishableStatusChecker $publishableStatusChecker,
        private TokenStorageInterface $tokenStorage,
    ) {
    }

    /**
     * @return array{totalItems: int, entries: list<array<string, mixed>>}
     */
    public function list(?string $resource, ?string $userIri, ?string $kind, int $page, bool $isReadByTool = false, bool $isMine = false, ?string $q = null, ?\DateTimeImmutable $after = null, ?\DateTimeImmutable $before = null): array
    {
        [$connection, $table, $columns] = $this->writer->table();
        $query = $connection->createQueryBuilder()->from($table);
        $denied = $this->deniedClasses($connection, $table, $columns);
        if ([] !== $denied) {
            $query->andWhere($query->expr()->notIn($columns['resourceClass'], ':denied'))->setParameter('denied', $denied, ArrayParameterType::STRING);
        }
        if (null !== $resource) {
            $query->andWhere($columns['resourceIri'] . ' = :resource')->setParameter('resource', $resource);
            $resourceId = $this->resourceId($resource);
            if (null !== $resourceId) {
                $query->andWhere(\sprintf('(%1$s = :resourceId OR %1$s IS NULL)', $columns['resourceId']))->setParameter('resourceId', $resourceId);
            }
        }
        if (null !== $kind) {
            $query->andWhere($columns['kind'] . ' = :kind')->setParameter('kind', $kind);
        }
        if (null !== $userIri || $isMine) {
            $userId = $isMine ? $this->callerId() : $this->userId($userIri);
            if (null === $userId) {
                return ['totalItems' => 0, 'entries' => []];
            }
            $query->andWhere($columns['user'] . ' = :user')->setParameter('user', $userId);
        }
        if (null !== $q) {
            $pattern = '%' . strtr($q, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            $query->andWhere($query->expr()->or(...array_map(static fn (string $column): string => \sprintf("LOWER(%s) LIKE LOWER(:q) ESCAPE '!'", $column), [$columns['label'], $columns['username'], $columns['agentName']])))
                ->setParameter('q', $pattern);
        }
        $zone = new \DateTimeZone(date_default_timezone_get());
        if (null !== $after) {
            $query->andWhere($columns['createdAt'] . ' >= :after')->setParameter('after', $after->setTimezone($zone), Types::DATETIME_IMMUTABLE);
        }
        if (null !== $before) {
            $query->andWhere($columns['createdAt'] . ' <= :before')->setParameter('before', $before->setTimezone($zone), Types::DATETIME_IMMUTABLE);
        }
        $total = (int) (clone $query)->select('COUNT(*)')->executeQuery()->fetchOne();
        $rows = $query->select('*')
            ->orderBy($columns['sequence'], 'DESC')
            ->addOrderBy($columns['id'], 'DESC')
            ->setFirstResult(($page - 1) * self::PER_PAGE)
            ->setMaxResults(self::PER_PAGE)
            ->executeQuery()
            ->fetchAllAssociative();

        $missing = $this->missing($rows, $columns);

        return ['totalItems' => $total, 'entries' => array_map(fn (array $row): array => $this->entry($row, $columns, $connection, false, $isReadByTool, $missing), $rows)];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(string $id, bool $unfiltered = false, bool $isReadByTool = false): ?array
    {
        [$connection, $table, $columns] = $this->writer->table();
        $query = $connection->createQueryBuilder();
        $row = $query->select('*')->from($table)->where($columns['id'] . ' = :id')->setParameter('id', $id)->executeQuery()->fetchAssociative();
        if (false === $row || !$this->isClassGranted((string) $row[$columns['resourceClass']])) {
            return null;
        }

        return $this->entry($row, $columns, $connection, $unfiltered, $isReadByTool, $this->missing([$row], $columns));
    }

    /**
     * @return array<string, mixed>|null
     */
    public function latest(string $iri, bool $isReadByTool = false): ?array
    {
        [$connection, $table, $columns] = $this->writer->table();
        $row = $connection->createQueryBuilder()->select('*')->from($table)->where($columns['resourceIri'] . ' = :iri')->setParameter('iri', $iri)->orderBy($columns['sequence'], 'DESC')->addOrderBy($columns['id'], 'DESC')->setMaxResults(1)->executeQuery()->fetchAssociative();

        return false === $row ? null : $this->entry($row, $columns, $connection, false, $isReadByTool, $this->missing([$row], $columns));
    }

    /**
     * @param list<string> $fields
     *
     * @return array<string, mixed>
     */
    public function versionAt(string $iri, ?string $resourceId, int $sequence, string $id, array $fields): array
    {
        $state = [];
        $this->fold($state, $iri, $resourceId, $sequence, $id, true, $fields);
        $this->fold($state, $iri, $resourceId, $sequence, $id, false, $fields);

        return $state;
    }

    /**
     * @param array<string, mixed> $state
     * @param list<string>         $fields
     */
    private function fold(array &$state, string $iri, ?string $resourceId, int $sequence, string $id, bool $isEarlier, array $fields): void
    {
        [$connection, $table, $columns] = $this->writer->table();
        $column = $columns[$isEarlier ? 'after' : 'before'];
        $direction = $isEarlier ? 'DESC' : 'ASC';
        $tie = $isEarlier ? '<=' : '>';
        $read = 0;
        while ($read < self::MAX_VERSIONS_READ && [] !== array_diff($fields, array_keys($state))) {
            $query = $connection->createQueryBuilder()
                ->select($columns['sequence'], $columns['id'], $column)
                ->from($table)
                ->where($columns['resourceIri'] . ' = :iri')
                ->andWhere(\sprintf('(%1$s %3$s :sequence OR (%1$s = :sequence AND %2$s %4$s :id))', $columns['sequence'], $columns['id'], $isEarlier ? '<' : '>', $tie))
                ->setParameter('iri', $iri)
                ->setParameter('sequence', $sequence, Types::BIGINT)
                ->setParameter('id', $id)
                ->orderBy($columns['sequence'], $direction)
                ->addOrderBy($columns['id'], $direction)
                ->setMaxResults(self::VERSION_PAGE);
            if (null !== $resourceId) {
                $query->andWhere(\sprintf('(%1$s = :resourceId OR %1$s IS NULL)', $columns['resourceId']))->setParameter('resourceId', $resourceId);
            }
            $rows = $query->executeQuery()->fetchAllAssociative();
            foreach ($rows as $row) {
                foreach ((array) ($connection->convertToPHPValue($row[$column], Types::JSON) ?? []) as $field => $value) {
                    if (\is_string($field) && !\array_key_exists($field, $state)) {
                        $state[$field] = $value;
                    }
                }
                $sequence = (int) $row[$columns['sequence']];
                $id = (string) $row[$columns['id']];
            }
            $tie = $isEarlier ? '<' : '>';
            $read += \count($rows);
            if (\count($rows) < self::VERSION_PAGE) {
                return;
            }
        }
    }

    /**
     * @param array<string, string> $columns
     *
     * @return list<string>
     */
    private function deniedClasses(Connection $connection, string $table, array $columns): array
    {
        $classes = $connection->createQueryBuilder()->select('DISTINCT ' . $columns['resourceClass'])->from($table)->executeQuery()->fetchFirstColumn();

        return array_values(array_filter(array_map(strval(...), $classes), fn (string $class): bool => !$this->isClassGranted($class)));
    }

    private function isClassGranted(string $class): bool
    {
        return class_exists($class) && $this->publishableStatusChecker->isGranted($class);
    }

    /**
     * @param array<string, mixed>  $row
     * @param array<string, string> $columns
     * @param array<string, true>   $missing
     *
     * @return array<string, mixed>
     */
    private function entry(array $row, array $columns, Connection $connection, bool $unfiltered, bool $isReadByTool, array $missing): array
    {
        $userId = $row[$columns['user']];
        $agentId = $row[$columns['agentId']];
        $before = $connection->convertToPHPValue($row[$columns['before']], Types::JSON);
        $after = $connection->convertToPHPValue($row[$columns['after']], Types::JSON);
        $kind = $row[$columns['kind']];
        $withheld = $this->fieldAccess->denied((string) $row[$columns['resourceClass']], array_values(array_unique([...array_keys($before ?? []), ...array_keys($after ?? [])])));
        if (!$unfiltered && [] !== $withheld) {
            $before = null === $before ? null : array_diff_key($before, array_flip($withheld));
            $after = null === $after ? null : array_diff_key($after, array_flip($withheld));
        }

        $entry = [
            '@id' => $this->urlGenerator->generate(ChangeHistoryRouteLoader::ENTRY, ['id' => strtolower((string) $row[$columns['id']])]),
            'id' => strtolower((string) $row[$columns['id']]),
            'resource' => $row[$columns['resourceIri']],
            'resourceType' => substr(strrchr('\\' . $row[$columns['resourceClass']], '\\'), 1),
            'kind' => $kind,
            'label' => $row[$columns['label']],
            'user' => match (true) {
                null === $userId && null === $row[$columns['username']] => null,
                $isReadByTool => ['self' => $this->isCaller($userId)],
                default => ['@id' => null === $userId ? null : $this->userIri((string) $userId), 'username' => $row[$columns['username']]],
            },
            'agent' => match (true) {
                null === $agentId => null,
                $isReadByTool => $this->isCallersConnection((string) $agentId) ? ['self' => true, 'name' => $row[$columns['agentName']]] : ['self' => false, 'name' => null],
                default => ['id' => $agentId, 'name' => $row[$columns['agentName']]],
            },
            'changeCount' => (int) $row[$columns['changeCount']],
            'createdAt' => $connection->convertToPHPValue($row[$columns['createdAt']], Types::DATETIME_IMMUTABLE)->format(\DATE_ATOM),
            'modifiedAt' => $connection->convertToPHPValue($row[$columns['modifiedAt']], Types::DATETIME_IMMUTABLE)->format(\DATE_ATOM),
            'before' => self::object($before),
            'after' => self::object($after),
            'restoredFrom' => $connection->convertToPHPValue($row[$columns['restoredFrom']], Types::JSON),
            'canRestore' => \in_array($kind, self::RESTORABLE, true) && !isset($missing[$row[$columns['resourceClass']] . ' ' . strtolower((string) $row[$columns['resourceId']])]),
        ];

        return $unfiltered ? $entry + ['withheld' => $withheld, 'sequence' => (int) $row[$columns['sequence']], 'resourceId' => $row[$columns['resourceId']]] : $entry;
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

    private function isCaller(mixed $userId): bool
    {
        $callerId = $this->callerId();

        return null !== $userId && null !== $callerId && strtolower($callerId) === strtolower((string) $userId);
    }

    private function callerId(): ?string
    {
        $user = $this->tokenStorage->getToken()?->getUser();

        return $user instanceof AbstractUser && null !== $user->getId() ? (string) $user->getId() : null;
    }

    private function isCallersConnection(string $agentId): bool
    {
        $token = $this->tokenStorage->getToken();

        return $token instanceof AssistantToken && $token->hasAttribute(AssistantToken::CONNECTION) && $agentId === $token->getAttribute(AssistantToken::CONNECTION);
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
     * @param array<string, string>      $columns
     *
     * @return array<string, true>
     */
    private function missing(array $rows, array $columns): array
    {
        $ids = [];
        foreach ($rows as $row) {
            if (null !== $row[$columns['resourceId']]) {
                $ids[(string) $row[$columns['resourceClass']]][strtolower((string) $row[$columns['resourceId']])] = true;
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
