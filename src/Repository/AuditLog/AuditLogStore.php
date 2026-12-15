<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Repository\AuditLog;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Silverback\ApiComponentsBundle\Entity\AuditLog\AuditLogEntry;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLogFilters;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLogRecord;

/**
 * @phpstan-type Row array{id: mixed, sequence: mixed, createdAt: \DateTimeImmutable, event: mixed, outcome: mixed, reason: mixed, actorId: mixed, actorUsername: mixed, assistantId: mixed, assistantName: mixed, targetIri: mixed, targetType: mixed, clientAddress: mixed, userAgent: mixed, attemptFingerprint: mixed, targetLabel: mixed, source: mixed, impersonatorId: mixed, impersonatorUsername: mixed}
 */
final readonly class AuditLogStore
{
    private const array CLEARED_ON_PSEUDONYMISE = ['clientAddress', 'userAgent', 'attemptFingerprint'];

    public function __construct(private ManagerRegistry $registry)
    {
    }

    public static function utc(\DateTimeImmutable $time): \DateTimeImmutable
    {
        return $time->setTimezone(new \DateTimeZone('UTC'));
    }

    public function insert(string $id, int $sequence, \DateTimeImmutable $createdAt, AuditLogRecord $record): bool
    {
        [$connection, $table, $columns] = $this->table();
        $insert = static fn (Connection $connection): int|string => $connection->insert($table, [
            $columns['id'] => $id,
            $columns['sequence'] => $sequence,
            $columns['createdAt'] => $createdAt,
            $columns['event'] => $record->event,
            $columns['outcome'] => $record->outcome,
            $columns['reason'] => $record->reason,
            $columns['actorId'] => $record->actorId,
            $columns['actorUsername'] => $record->actorUsername,
            $columns['assistantId'] => $record->assistantId,
            $columns['assistantName'] => $record->assistantName,
            $columns['targetIri'] => $record->targetIri,
            $columns['targetType'] => $record->targetType,
            $columns['clientAddress'] => $record->clientAddress,
            $columns['userAgent'] => $record->userAgent,
            $columns['attemptFingerprint'] => $record->attemptFingerprint,
            $columns['targetLabel'] => $record->targetLabel,
            $columns['source'] => $record->source,
            $columns['impersonatorId'] => $record->impersonatorId,
            $columns['impersonatorUsername'] => $record->impersonatorUsername,
        ], [
            $columns['sequence'] => ParameterType::INTEGER,
            $columns['createdAt'] => Types::DATETIME_IMMUTABLE,
        ]);
        $inTransaction = $connection->isTransactionActive();
        $inTransaction ? $connection->transactional($insert) : $insert($connection);

        return $inTransaction;
    }

    /**
     * @param list<string> $ids
     *
     * @return list<string>
     */
    public function existingIds(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }
        [$connection, $table, $columns] = $this->table();

        return array_map(strval(...), $connection->createQueryBuilder()
            ->select($columns['id'])
            ->from($table)
            ->where($columns['id'] . ' IN (:ids)')
            ->setParameter('ids', $ids, ArrayParameterType::STRING)
            ->executeQuery()
            ->fetchFirstColumn());
    }

    /**
     * @return array{int, list<Row>}
     */
    public function findPage(AuditLogFilters $filters, int $offset, int $limit): array
    {
        [$connection, $table, $columns] = $this->table();
        $query = $connection->createQueryBuilder()->from($table);
        $this->applyFilters($query, $columns, $filters);
        $total = (int) (clone $query)->select('COUNT(*)')->executeQuery()->fetchOne();
        $rows = $query->select('*')
            ->orderBy($columns['sequence'], 'DESC')
            ->addOrderBy($columns['id'], 'DESC')
            ->setFirstResult($offset)
            ->setMaxResults($limit)
            ->executeQuery()
            ->fetchAllAssociative();

        return [$total, $this->rows($connection, $columns, $rows)];
    }

    /**
     * @return list<Row>
     */
    public function findAboutUser(string $userId, string $userIri, int $limit): array
    {
        [$connection, $table, $columns] = $this->table();
        $rows = $connection->createQueryBuilder()
            ->select('*')
            ->from($table)
            ->where($columns['actorId'] . ' = :id OR ' . $columns['impersonatorId'] . ' = :id OR ' . $columns['targetIri'] . ' = :iri')
            ->setParameter('id', strtolower($userId))
            ->setParameter('iri', $userIri)
            ->orderBy($columns['sequence'], 'DESC')
            ->addOrderBy($columns['id'], 'DESC')
            ->setMaxResults($limit)
            ->executeQuery()
            ->fetchAllAssociative();

        return $this->rows($connection, $columns, $rows);
    }

    public function deleteCreatedBefore(\DateTimeImmutable $cutoff): int
    {
        [$connection, $table, $columns] = $this->table();

        return (int) $connection->createQueryBuilder()
            ->delete($table)
            ->where($columns['createdAt'] . ' < :cutoff')
            ->setParameter('cutoff', $cutoff, Types::DATETIME_IMMUTABLE)
            ->executeStatement();
    }

    public function clearClientAddressesCreatedBefore(\DateTimeImmutable $cutoff): int
    {
        [$connection, $table, $columns] = $this->table();

        return (int) $connection->createQueryBuilder()
            ->update($table)
            ->set($columns['clientAddress'], 'NULL')
            ->where($columns['createdAt'] . ' < :cutoff')
            ->andWhere($columns['clientAddress'] . ' IS NOT NULL')
            ->setParameter('cutoff', $cutoff, Types::DATETIME_IMMUTABLE)
            ->executeStatement();
    }

    public function countLabelled(string $label): int
    {
        [$connection, $table, $columns] = $this->table();

        return (int) $connection->createQueryBuilder()
            ->select('COUNT(*)')
            ->from($table)
            ->where($columns['actorUsername'] . ' = :label OR ' . $columns['targetLabel'] . ' = :label OR ' . $columns['impersonatorUsername'] . ' = :label')
            ->setParameter('label', $label)
            ->executeQuery()
            ->fetchOne();
    }

    /**
     * @return list<string>
     */
    public function namesRecordedFor(string $userId): array
    {
        [$connection, $table, $columns] = $this->table();
        $recorded = [];
        foreach (['actorId' => 'actorUsername', 'impersonatorId' => 'impersonatorUsername'] as $idField => $nameField) {
            $recorded = [...$recorded, ...$connection->createQueryBuilder()
                ->select('DISTINCT ' . $columns[$nameField])
                ->from($table)
                ->where($columns[$idField] . ' = :id')
                ->andWhere($columns[$nameField] . ' IS NOT NULL')
                ->setParameter('id', $userId)
                ->executeQuery()
                ->fetchFirstColumn()];
        }

        return array_map(strval(...), $recorded);
    }

    /**
     * @return list<string>
     */
    public function actorIdsNamed(string $name): array
    {
        [$connection, $table, $columns] = $this->table();

        return array_map(strval(...), $connection->createQueryBuilder()
            ->select('DISTINCT ' . $columns['actorId'])
            ->from($table)
            ->where('LOWER(' . $columns['actorUsername'] . ') = LOWER(:name)')
            ->andWhere($columns['actorId'] . ' IS NOT NULL')
            ->setParameter('name', trim($name))
            ->executeQuery()
            ->fetchFirstColumn());
    }

    /**
     * @param array<string, ?string> $set
     * @param list<string>           $values
     */
    public function pseudonymise(array $set, string $field, array $values, bool $caseInsensitive = false): void
    {
        [$connection, $table, $columns] = $this->table();
        $query = $connection->createQueryBuilder()->update($table);
        foreach ($set as $column => $value) {
            null === $value ? $query->set($columns[$column], 'NULL') : $query->set($columns[$column], ':set_' . $column)->setParameter('set_' . $column, $value);
        }
        foreach (self::CLEARED_ON_PSEUDONYMISE as $column) {
            $query->set($columns[$column], 'NULL');
        }
        if ($caseInsensitive) {
            $placeholders = [];
            foreach ($values as $index => $value) {
                $placeholders[] = 'LOWER(:value_' . $index . ')';
                $query->setParameter('value_' . $index, $value);
            }
            $query->where('LOWER(' . $columns[$field] . ') IN (' . implode(', ', $placeholders) . ')');
        } else {
            $query->where($columns[$field] . ' IN (:values)')->setParameter('values', $values, ArrayParameterType::STRING);
        }
        $query->executeStatement();
    }

    /**
     * @return array{Connection, string, array<string, string>}
     */
    public function table(): array
    {
        $entityManager = $this->registry->getManagerForClass(AuditLogEntry::class);
        \assert($entityManager instanceof EntityManagerInterface);
        $metadata = $entityManager->getClassMetadata(AuditLogEntry::class);
        $columns = [];
        foreach ($metadata->getFieldNames() as $field) {
            $columns[$field] = $metadata->getColumnName($field);
        }

        return [$entityManager->getConnection(), $metadata->getTableName(), $columns];
    }

    /**
     * @param array<string, string> $columns
     */
    private function applyFilters(QueryBuilder $query, array $columns, AuditLogFilters $filters): void
    {
        foreach (['actorId' => $filters->actorId, 'event' => $filters->event, 'targetIri' => $filters->targetIri, 'outcome' => $filters->outcome] as $field => $value) {
            if (null !== $value) {
                $query->andWhere($columns[$field] . ' = :' . $field)->setParameter($field, $value);
            }
        }
        if (null !== $filters->after) {
            $query->andWhere($columns['createdAt'] . ' >= :after')->setParameter('after', self::utc($filters->after), Types::DATETIME_IMMUTABLE);
        }
        if (null !== $filters->before) {
            $query->andWhere($columns['createdAt'] . ' <= :before')->setParameter('before', self::utc($filters->before), Types::DATETIME_IMMUTABLE);
        }
    }

    /**
     * @param array<string, string>      $columns
     * @param list<array<string, mixed>> $rows
     *
     * @return list<Row>
     */
    private function rows(Connection $connection, array $columns, array $rows): array
    {
        return array_map(static function (array $row) use ($connection, $columns): array {
            $values = [];
            foreach ($columns as $field => $column) {
                $values[$field] = $row[$column];
            }
            $createdAt = $connection->convertToPHPValue($row[$columns['createdAt']], Types::DATETIME_IMMUTABLE);
            \assert($createdAt instanceof \DateTimeImmutable);
            $values['createdAt'] = $createdAt;

            return $values;
        }, $rows);
    }
}
