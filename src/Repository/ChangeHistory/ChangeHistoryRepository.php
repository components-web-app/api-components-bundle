<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Repository\ChangeHistory;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Silverback\ApiComponentsBundle\ChangeHistory\Entity\ChangeHistoryEntry;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Helper\ChangeHistory\ChangeHistoryFilters;
use Silverback\ApiComponentsBundle\Helper\ChangeHistory\ChangeHistoryRecorder;

/**
 * @phpstan-import-type Change from ChangeHistoryRecorder
 *
 * @phpstan-type Row array<string, mixed>
 */
final readonly class ChangeHistoryRepository
{
    public const int BATCH = 500;
    private const int DELETE_CHUNK = 500;
    private const array JSON_FIELDS = ['before', 'after', 'restoredFrom'];
    private const array DATE_FIELDS = ['createdAt', 'modifiedAt'];

    public function __construct(private ManagerRegistry $registry)
    {
    }

    /**
     * @param Change                                                                          $change
     * @param array{userId: ?string, username: ?string, agentId: ?string, agentName: ?string} $author
     */
    public function insert(string $id, array $change, array $author, int $sequence, \DateTimeImmutable $now): void
    {
        [$connection, $table, $columns] = $this->table();
        $connection->insert($table, [
            $columns['id'] => $id,
            $columns['resourceIri'] => $change['resourceIri'],
            $columns['resourceId'] => $change['resourceId'] ?? null,
            $columns['resourceClass'] => $change['resourceClass'],
            $columns['kind'] => $change['kind'],
            $columns['label'] => $change['label'],
            $columns['username'] => null === $author['username'] ? null : mb_substr($author['username'], 0, 255),
            $columns['user'] => $author['userId'],
            $columns['agentId'] => $author['agentId'],
            $columns['agentName'] => null === $author['agentName'] ? null : mb_substr($author['agentName'], 0, 100),
            $columns['before'] => $change['before'],
            $columns['after'] => $change['after'],
            $columns['restoredFrom'] => $change['restoredFrom'] ?? null,
            $columns['changeCount'] => 1,
            $columns['sequence'] => $sequence,
            $columns['createdAt'] => $now,
            $columns['modifiedAt'] => $now,
        ], [
            $columns['before'] => Types::JSON,
            $columns['after'] => Types::JSON,
            $columns['restoredFrom'] => Types::JSON,
            $columns['createdAt'] => Types::DATETIME_IMMUTABLE,
            $columns['modifiedAt'] => Types::DATETIME_IMMUTABLE,
        ]);
    }

    /**
     * @return array{id: string, resourceId: mixed, kind: mixed, user: mixed, username: mixed, agentId: mixed, changeCount: int, modifiedAt: \DateTimeImmutable, before: array<string, mixed>, after: array<string, mixed>}|null
     */
    public function findLatestToMerge(string $iri): ?array
    {
        [$connection, $table, $columns] = $this->table();
        $latest = $connection->createQueryBuilder()
            ->select($columns['id'], $columns['resourceId'], $columns['kind'], $columns['user'], $columns['username'], $columns['agentId'], $columns['changeCount'], $columns['modifiedAt'], $columns['before'], $columns['after'])
            ->from($table)
            ->where($columns['resourceIri'] . ' = :iri')
            ->setParameter('iri', $iri)
            ->orderBy($columns['sequence'], 'DESC')
            ->addOrderBy($columns['id'], 'DESC')
            ->setMaxResults(1)
            ->executeQuery()
            ->fetchAssociative();
        if (false === $latest) {
            return null;
        }
        $modifiedAt = $connection->convertToPHPValue($latest[$columns['modifiedAt']], Types::DATETIME_IMMUTABLE);
        \assert($modifiedAt instanceof \DateTimeImmutable);

        return [
            'id' => (string) $latest[$columns['id']],
            'resourceId' => $latest[$columns['resourceId']],
            'kind' => $latest[$columns['kind']],
            'user' => $latest[$columns['user']],
            'username' => $latest[$columns['username']],
            'agentId' => $latest[$columns['agentId']],
            'changeCount' => (int) $latest[$columns['changeCount']],
            'modifiedAt' => $modifiedAt,
            'before' => $connection->convertToPHPValue($latest[$columns['before']], Types::JSON) ?? [],
            'after' => $connection->convertToPHPValue($latest[$columns['after']], Types::JSON) ?? [],
        ];
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     */
    public function mergeInto(string $id, int $changeCount, array $before, array $after, \DateTimeImmutable $now, int $sequence): bool
    {
        [$connection, $table, $columns] = $this->table();

        return 1 === $connection->executeStatement(
            \sprintf('UPDATE %1$s SET %2$s = ?, %3$s = ?, %4$s = ?, %7$s = ?, %5$s = %5$s + 1 WHERE %6$s = ? AND %5$s = ?', $table, $columns['before'], $columns['after'], $columns['modifiedAt'], $columns['changeCount'], $columns['id'], $columns['sequence']),
            [$before, $after, $now, $sequence, $id, $changeCount],
            [Types::JSON, Types::JSON, Types::DATETIME_IMMUTABLE, Types::BIGINT, Types::STRING, Types::INTEGER],
        );
    }

    /**
     * @return list<string>
     */
    public function resourceClasses(): array
    {
        [$connection, $table, $columns] = $this->table();

        return array_map(strval(...), $connection->createQueryBuilder()->select('DISTINCT ' . $columns['resourceClass'])->from($table)->executeQuery()->fetchFirstColumn());
    }

    /**
     * @return array{int, list<Row>}
     */
    public function findPage(ChangeHistoryFilters $filters, int $offset, int $limit): array
    {
        [$connection, $table, $columns] = $this->table();
        $query = $connection->createQueryBuilder()->from($table);
        if ([] !== $filters->deniedClasses) {
            $query->andWhere($query->expr()->notIn($columns['resourceClass'], ':denied'))->setParameter('denied', $filters->deniedClasses, ArrayParameterType::STRING);
        }
        if (null !== $filters->resourceIri) {
            $query->andWhere($columns['resourceIri'] . ' = :resource')->setParameter('resource', $filters->resourceIri);
            if (null !== $filters->resourceId) {
                $query->andWhere(\sprintf('(%1$s = :resourceId OR %1$s IS NULL)', $columns['resourceId']))->setParameter('resourceId', $filters->resourceId);
            }
        }
        if (null !== $filters->kind) {
            $query->andWhere($columns['kind'] . ' = :kind')->setParameter('kind', $filters->kind);
        }
        if (null !== $filters->userId) {
            $query->andWhere($columns['user'] . ' = :user')->setParameter('user', $filters->userId);
        }
        if (null !== $filters->q) {
            $pattern = '%' . strtr($filters->q, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            $query->andWhere($query->expr()->or(...array_map(static fn (string $column): string => \sprintf("LOWER(%s) LIKE LOWER(:q) ESCAPE '!'", $column), [$columns['label'], $columns['username'], $columns['agentName']])))
                ->setParameter('q', $pattern);
        }
        $zone = new \DateTimeZone(date_default_timezone_get());
        if (null !== $filters->after) {
            $query->andWhere($columns['createdAt'] . ' >= :after')->setParameter('after', $filters->after->setTimezone($zone), Types::DATETIME_IMMUTABLE);
        }
        if (null !== $filters->before) {
            $query->andWhere($columns['createdAt'] . ' <= :before')->setParameter('before', $filters->before->setTimezone($zone), Types::DATETIME_IMMUTABLE);
        }
        $total = (int) (clone $query)->select('COUNT(*)')->executeQuery()->fetchOne();
        $rows = $query->select('*')
            ->orderBy($columns['sequence'], 'DESC')
            ->addOrderBy($columns['id'], 'DESC')
            ->setFirstResult($offset)
            ->setMaxResults($limit)
            ->executeQuery()
            ->fetchAllAssociative();

        return [$total, array_map(fn (array $row): array => $this->row($connection, $columns, $row), $rows)];
    }

    /**
     * @return Row|null
     */
    public function find(string $id): ?array
    {
        [$connection, $table, $columns] = $this->table();
        $row = $connection->createQueryBuilder()->select('*')->from($table)->where($columns['id'] . ' = :id')->setParameter('id', $id)->executeQuery()->fetchAssociative();

        return false === $row ? null : $this->row($connection, $columns, $row);
    }

    /**
     * @return Row|null
     */
    public function findLatest(string $iri): ?array
    {
        [$connection, $table, $columns] = $this->table();
        $row = $connection->createQueryBuilder()->select('*')->from($table)->where($columns['resourceIri'] . ' = :iri')->setParameter('iri', $iri)->orderBy($columns['sequence'], 'DESC')->addOrderBy($columns['id'], 'DESC')->setMaxResults(1)->executeQuery()->fetchAssociative();

        return false === $row ? null : $this->row($connection, $columns, $row);
    }

    /**
     * @return list<array{sequence: int, id: string, values: array<array-key, mixed>}>
     */
    public function findVersions(string $iri, ?string $resourceId, int $sequence, string $id, bool $isEarlier, bool $includesId, int $limit): array
    {
        [$connection, $table, $columns] = $this->table();
        $column = $columns[$isEarlier ? 'after' : 'before'];
        $direction = $isEarlier ? 'DESC' : 'ASC';
        $tie = $isEarlier ? ($includesId ? '<=' : '<') : '>';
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
            ->setMaxResults($limit);
        if (null !== $resourceId) {
            $query->andWhere(\sprintf('(%1$s = :resourceId OR %1$s IS NULL)', $columns['resourceId']))->setParameter('resourceId', $resourceId);
        }

        return array_map(static fn (array $row): array => [
            'sequence' => (int) $row[$columns['sequence']],
            'id' => (string) $row[$columns['id']],
            'values' => (array) ($connection->convertToPHPValue($row[$column], Types::JSON) ?? []),
        ], $query->executeQuery()->fetchAllAssociative());
    }

    /**
     * @param class-string     $class
     * @param list<int|string> $ids
     *
     * @return list<string>|null
     */
    public function existingResourceIds(string $class, array $ids): ?array
    {
        $entityManager = $this->registry->getManagerForClass($class);
        if (!$entityManager instanceof EntityManagerInterface || $entityManager->getMetadataFactory()->isTransient($class)) {
            return null;
        }
        $identifier = $entityManager->getClassMetadata($class)->getIdentifierFieldNames();
        if (1 !== \count($identifier)) {
            return null;
        }

        return array_map(static fn (mixed $id): string => strtolower((string) $id), $entityManager->createQueryBuilder()
            ->select(\sprintf('entity.%s', $identifier[0]))
            ->from($class, 'entity')
            ->where(\sprintf('entity.%s IN (:ids)', $identifier[0]))
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getSingleColumnResult());
    }

    /**
     * @return list<string>
     */
    public function idsModifiedBefore(\DateTimeImmutable $cutoff): array
    {
        [$connection, $table, $columns] = $this->table();

        return array_map(strval(...), $connection->createQueryBuilder()
            ->select($columns['id'])
            ->from($table)
            ->where($columns['modifiedAt'] . ' < :cutoff')
            ->setParameter('cutoff', $cutoff, Types::DATETIME_IMMUTABLE)
            ->executeQuery()
            ->fetchFirstColumn());
    }

    public function count(): int
    {
        [$connection, $table] = $this->table();

        return (int) $connection->createQueryBuilder()->select('COUNT(*)')->from($table)->executeQuery()->fetchOne();
    }

    /**
     * @return list<string>
     */
    public function oldestIds(int $limit): array
    {
        [$connection, $table, $columns] = $this->table();

        return array_map(strval(...), $connection->createQueryBuilder()
            ->select($columns['id'])
            ->from($table)
            ->orderBy($columns['sequence'], 'ASC')
            ->addOrderBy($columns['id'], 'ASC')
            ->setMaxResults($limit)
            ->executeQuery()
            ->fetchFirstColumn());
    }

    /**
     * @return list<array{string, string}>
     */
    public function publishesNewestFirst(): array
    {
        [$connection, $table, $columns] = $this->table();

        return array_map(static fn (array $row): array => [(string) $row[0], (string) $row[1]], $connection->createQueryBuilder()
            ->select($columns['id'], $columns['resourceIri'])
            ->from($table)
            ->where($columns['kind'] . ' = :kind')
            ->setParameter('kind', ChangeHistoryRecorder::PUBLISH)
            ->orderBy($columns['sequence'], 'DESC')
            ->addOrderBy($columns['id'], 'DESC')
            ->executeQuery()
            ->fetchAllNumeric());
    }

    /**
     * @param array<string> $ids
     */
    public function delete(array $ids): int
    {
        [$connection, $table, $columns] = $this->table();
        $deleted = 0;
        foreach (array_chunk(array_values($ids), self::DELETE_CHUNK) as $chunk) {
            $deleted += (int) $connection->createQueryBuilder()
                ->delete($table)
                ->where($columns['id'] . ' IN (:ids)')
                ->setParameter('ids', $chunk, ArrayParameterType::STRING)
                ->executeStatement();
        }

        return $deleted;
    }

    public function countByUsername(string $username): int
    {
        return (int) $this->entityManager()->createQuery(\sprintf('SELECT COUNT(e.id) FROM %s e WHERE e.username = :label', ChangeHistoryEntry::class))
            ->setParameter('label', $username)
            ->getSingleScalarResult();
    }

    /**
     * @return list<string>
     */
    public function idsByUser(AbstractUser $user): array
    {
        return array_map(static fn (array $row): string => (string) $row['id'], $this->entityManager()->createQuery(\sprintf('SELECT e.id FROM %s e WHERE e.user = :user', ChangeHistoryEntry::class))
            ->setParameter('user', $user)
            ->getArrayResult());
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function findByUser(AbstractUser $user, int $limit): array
    {
        return $this->entityManager()->createQuery(\sprintf('SELECT e.resourceIri, e.resourceClass, e.kind, e.label, e.username, e.agentId, e.agentName, e.changeCount, e.createdAt, e.modifiedAt FROM %s e WHERE e.user = :user ORDER BY e.sequence DESC, e.id DESC', ChangeHistoryEntry::class))
            ->setParameter('user', $user)
            ->setMaxResults($limit)
            ->getArrayResult();
    }

    /**
     * @param list<string> $ids
     */
    public function pseudonymise(array $ids, string $pseudonym): void
    {
        foreach (array_chunk($ids, self::BATCH) as $chunk) {
            $this->entityManager()->createQuery(\sprintf('UPDATE %s e SET e.username = :pseudonym, e.agentName = NULL WHERE e.id IN (:ids)', ChangeHistoryEntry::class))
                ->setParameter('pseudonym', $pseudonym)
                ->setParameter('ids', $chunk)
                ->execute();
        }
    }

    /**
     * @param list<string> $names
     */
    public function pseudonymiseNamed(array $names, string $pseudonym): void
    {
        $placeholders = [];
        $query = $this->entityManager()->createQueryBuilder()
            ->update(ChangeHistoryEntry::class, 'e')
            ->set('e.username', ':pseudonym')
            ->set('e.agentName', 'NULL')
            ->setParameter('pseudonym', $pseudonym);
        foreach ($names as $index => $name) {
            $placeholders[] = 'LOWER(:name_' . $index . ')';
            $query->setParameter('name_' . $index, $name);
        }
        $query->where('LOWER(e.username) IN (' . implode(', ', $placeholders) . ')')->getQuery()->execute();
    }

    /**
     * @param list<string> $needles
     */
    public function scrubValues(array $needles): void
    {
        $entityManager = $this->entityManager();
        for ($offset = 0;; $offset += self::BATCH) {
            $rows = $entityManager->createQuery(\sprintf('SELECT e.id, e.before, e.after, e.restoredFrom FROM %s e ORDER BY e.id ASC', ChangeHistoryEntry::class))
                ->setFirstResult($offset)
                ->setMaxResults(self::BATCH)
                ->getArrayResult();
            foreach ($rows as $row) {
                $changed = [];
                foreach (self::JSON_FIELDS as $field) {
                    $scrubbed = self::scrub($row[$field], $needles);
                    if ($scrubbed !== $row[$field]) {
                        $changed[$field] = $scrubbed;
                    }
                }
                if ([] === $changed) {
                    continue;
                }
                $update = $entityManager->createQueryBuilder()->update(ChangeHistoryEntry::class, 'e')->where('e.id = :id')->setParameter('id', $row['id']);
                foreach ($changed as $field => $value) {
                    $update->set('e.' . $field, ':' . $field)->setParameter($field, $value, 'json');
                }
                $update->getQuery()->execute();
            }
            if (\count($rows) < self::BATCH) {
                return;
            }
        }
    }

    /**
     * @return array{Connection, string, array<string, string>}
     */
    public function table(): array
    {
        $entityManager = $this->entityManager();
        $metadata = $entityManager->getClassMetadata(ChangeHistoryEntry::class);
        $columns = [];
        foreach ($metadata->getFieldNames() as $field) {
            $columns[$field] = $metadata->getColumnName($field);
        }
        $columns['user'] = $metadata->getSingleAssociationJoinColumnName('user');

        return [$entityManager->getConnection(), $metadata->getTableName(), $columns];
    }

    /**
     * @param list<string> $needles
     */
    private static function scrub(mixed $value, array $needles): mixed
    {
        if (\is_string($value)) {
            return \in_array(mb_strtolower(trim($value)), $needles, true) ? null : $value;
        }
        if (\is_array($value)) {
            return array_map(static fn (mixed $item): mixed => self::scrub($item, $needles), $value);
        }

        return $value;
    }

    private function entityManager(): EntityManagerInterface
    {
        $entityManager = $this->registry->getManagerForClass(ChangeHistoryEntry::class);
        \assert($entityManager instanceof EntityManagerInterface);

        return $entityManager;
    }

    /**
     * @param array<string, string> $columns
     * @param array<string, mixed>  $row
     *
     * @return Row
     */
    private function row(Connection $connection, array $columns, array $row): array
    {
        $values = [];
        foreach ($columns as $field => $column) {
            $values[$field] = $row[$column];
        }
        foreach (self::JSON_FIELDS as $field) {
            $values[$field] = $connection->convertToPHPValue($row[$columns[$field]], Types::JSON);
        }
        foreach (self::DATE_FIELDS as $field) {
            $values[$field] = $connection->convertToPHPValue($row[$columns[$field]], Types::DATETIME_IMMUTABLE);
        }

        return $values;
    }
}
