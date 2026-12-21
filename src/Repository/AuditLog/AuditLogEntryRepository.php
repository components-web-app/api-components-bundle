<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Repository\AuditLog;

use Cwa\ApiBundle\Entity\AuditLog\AuditLogEntry;
use Cwa\ApiBundle\Helper\AuditLog\AuditLog;
use Cwa\ApiBundle\Helper\AuditLog\AuditLogFilters;
use Cwa\ApiBundle\Helper\AuditLog\AuditLogRecord;
use Cwa\ApiBundle\Helper\Session\IdleTimeout;
use Cwa\ApiBundle\Helper\Session\SessionMaxAge;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @phpstan-type Row array{id: mixed, sequence: mixed, createdAt: mixed, event: mixed, outcome: mixed, reason: mixed, actorId: mixed, actorUsername: mixed, assistantId: mixed, assistantName: mixed, targetIri: mixed, targetType: mixed, clientAddress: mixed, userAgent: mixed, attemptFingerprint: mixed, targetLabel: mixed, source: mixed, impersonatorId: mixed, impersonatorUsername: mixed}
 *
 * @extends ServiceEntityRepository<AuditLogEntry>
 */
class AuditLogEntryRepository extends ServiceEntityRepository
{
    public const string TIMED_OUT = 'timed_out';
    private const array SEARCHED = ['actorUsername', 'targetLabel', 'assistantName', 'impersonatorUsername', 'clientAddress', 'userAgent', 'event', 'reason'];
    private const array CLEARED_ON_PSEUDONYMISE = ['clientAddress', 'userAgent', 'attemptFingerprint'];

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AuditLogEntry::class);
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

        return [$total, $this->rows($columns, $rows)];
    }

    /**
     * @return iterable<Row>
     */
    public function iterateNewest(AuditLogFilters $filters, int $limit): iterable
    {
        [$connection, $table, $columns] = $this->table();
        $query = $connection->createQueryBuilder()
            ->select('*')
            ->from($table)
            ->orderBy($columns['sequence'], 'DESC')
            ->addOrderBy($columns['id'], 'DESC')
            ->setMaxResults($limit);
        $this->applyFilters($query, $columns, $filters);
        foreach ($query->executeQuery()->iterateAssociative() as $row) {
            yield $this->rows($columns, [$row])[0];
        }
    }

    /**
     * @return array{int, string}|null the entry's place in the list's order
     */
    public function findPosition(string $id): ?array
    {
        [$connection, $table, $columns] = $this->table();
        $row = $connection->createQueryBuilder()
            ->select($columns['sequence'] . ' AS sequence_found', $columns['id'] . ' AS id_found')
            ->from($table)
            ->where($columns['id'] . ' = :id')
            ->setParameter('id', $id)
            ->executeQuery()
            ->fetchAssociative();

        return false === $row ? null : [(int) $row['sequence_found'], (string) $row['id_found']];
    }

    /**
     * @return array{total: int, failures: int, timedOut: int, first: ?\DateTimeImmutable, last: ?\DateTimeImmutable}
     */
    public function totals(AuditLogFilters $filters): array
    {
        [$connection, $table, $columns] = $this->table();
        $query = $connection->createQueryBuilder()
            ->select('COUNT(*) AS total', \sprintf("SUM(CASE WHEN %s = '%s' THEN 1 ELSE 0 END) AS failures", $columns['outcome'], AuditLog::FAILURE), \sprintf('SUM(CASE WHEN %s THEN 1 ELSE 0 END) AS timed_out', self::timedOut($columns)), \sprintf('MIN(%s) AS first_at', $columns['createdAt']), \sprintf('MAX(%s) AS last_at', $columns['createdAt']))
            ->from($table);
        $this->applyFilters($query, $columns, $filters);
        $row = $query->executeQuery()->fetchAssociative() ?: [];
        $time = static function (mixed $value) use ($connection): ?\DateTimeImmutable {
            $stored = $connection->convertToPHPValue($value, Types::DATETIME_IMMUTABLE);

            return $stored instanceof \DateTimeImmutable ? new \DateTimeImmutable($stored->format('Y-m-d H:i:s'), new \DateTimeZone('UTC')) : null;
        };

        return ['total' => (int) ($row['total'] ?? 0), 'failures' => (int) ($row['failures'] ?? 0), 'timedOut' => (int) ($row['timed_out'] ?? 0), 'first' => $time($row['first_at'] ?? null), 'last' => $time($row['last_at'] ?? null)];
    }

    /**
     * @param list<\DateTimeImmutable> $bounds the start of each period after the first
     *
     * @return array<int, array<string, int>> counts by outcome, sessions that timed out being TIMED_OUT, by the period's index
     */
    public function countByPeriod(AuditLogFilters $filters, array $bounds): array
    {
        [$connection, $table, $columns] = $this->table();
        $entries = $connection->createQueryBuilder()->from($table);
        $cases = '';
        foreach ($bounds as $index => $bound) {
            $cases .= \sprintf(' WHEN %s < :bound_%d THEN %d', $columns['createdAt'], $index, $index);
            $entries->setParameter('bound_' . $index, self::utc($bound), Types::DATETIME_IMMUTABLE);
        }
        $entries->select(\sprintf("CASE WHEN %s THEN '%s' ELSE %s END AS outcome", self::timedOut($columns), self::TIMED_OUT, $columns['outcome']), ('' === $cases ? '0' : \sprintf('CASE%s ELSE %d END', $cases, \count($bounds))) . ' AS period');
        $this->applyFilters($entries, $columns, $filters);

        $counts = [];
        foreach ($connection->executeQuery(\sprintf('SELECT period, outcome, COUNT(*) AS total FROM (%s) entries GROUP BY period, outcome', $entries->getSQL()), $entries->getParameters(), $entries->getParameterTypes())->fetchAllAssociative() as $row) {
            $counts[(int) $row['period']][(string) $row['outcome']] = (int) $row['total'];
        }

        return $counts;
    }

    /**
     * @return list<array{value: string, count: int}>
     */
    public function countByValue(AuditLogFilters $filters, string $field, int $limit): array
    {
        [$connection, $table, $columns] = $this->table();
        $query = $connection->createQueryBuilder()
            ->select($columns[$field] . ' AS value_counted', 'COUNT(*) AS total')
            ->from($table)
            ->where($columns[$field] . ' IS NOT NULL')
            ->groupBy($columns[$field])
            ->orderBy('total', 'DESC')
            ->addOrderBy($columns[$field], 'ASC')
            ->setMaxResults($limit);
        $this->applyFilters($query, $columns, $filters);

        return array_map(static fn (array $row): array => ['value' => (string) $row['value_counted'], 'count' => (int) $row['total']], $query->executeQuery()->fetchAllAssociative());
    }

    /**
     * @return array<string, ?string> the username on each actor's newest matching entry, by id
     */
    public function latestActorNames(AuditLogFilters $filters): array
    {
        if ([] === ($filters->include['actorId'] ?? [])) {
            return [];
        }
        [$connection, $table, $columns] = $this->table();
        $newest = $connection->createQueryBuilder()
            ->select($columns['actorId'] . ' AS actor', \sprintf('MAX(%s) AS newest', $columns['sequence']))
            ->from($table)
            ->groupBy($columns['actorId']);
        $this->applyFilters($newest, $columns, $filters);

        $names = [];
        foreach ($connection->executeQuery(\sprintf('SELECT e.%1$s AS actor, e.%2$s AS name FROM %3$s e INNER JOIN (%4$s) n ON e.%1$s = n.actor AND e.%5$s = n.newest', $columns['actorId'], $columns['actorUsername'], $table, $newest->getSQL(), $columns['sequence']), $newest->getParameters(), $newest->getParameterTypes())->fetchAllAssociative() as $row) {
            $names[(string) $row['actor']] = null === $row['name'] ? null : (string) $row['name'];
        }

        return $names;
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

        return $this->rows($columns, $rows);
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
        $entityManager = $this->getEntityManager();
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
    private static function timedOut(array $columns): string
    {
        return \sprintf("%s = '%s' AND %s = '%s' AND %s IN ('%s', '%s')", $columns['event'], AuditLog::SESSION_REFRESH, $columns['outcome'], AuditLog::FAILURE, $columns['reason'], IdleTimeout::REASON, SessionMaxAge::REASON);
    }

    /**
     * @param array<string, string> $columns
     */
    private function applyFilters(QueryBuilder $query, array $columns, AuditLogFilters $filters): void
    {
        foreach ($filters->include as $field => $values) {
            $query->andWhere($columns[$field] . ' IN (:include_' . $field . ')')->setParameter('include_' . $field, $values, ArrayParameterType::STRING);
        }
        foreach ($filters->exclude as $field => $values) {
            $query->andWhere('(' . $columns[$field] . ' IS NULL OR ' . $columns[$field] . ' NOT IN (:exclude_' . $field . '))')->setParameter('exclude_' . $field, $values, ArrayParameterType::STRING);
        }
        foreach ($filters->words as $index => $word) {
            $query->andWhere('(' . implode(' OR ', array_map(static fn (string $field): string => \sprintf("LOWER(%s) LIKE LOWER(:word_%d) ESCAPE '!'", $columns[$field], $index), self::SEARCHED)) . ')')
                ->setParameter('word_' . $index, '%' . strtr($word, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%');
        }
        if (null !== $filters->after) {
            $query->andWhere($columns['createdAt'] . ' >= :after')->setParameter('after', self::utc($filters->after), Types::DATETIME_IMMUTABLE);
        }
        if (null !== $filters->before) {
            $query->andWhere($columns['createdAt'] . ' <= :before')->setParameter('before', self::utc($filters->before), Types::DATETIME_IMMUTABLE);
        }
        foreach (['up_to' => ['<', '<=', $filters->upTo], 'newer_than' => ['>', '>', $filters->newerThan]] as $name => [$sequence, $id, $position]) {
            if (null !== $position) {
                $query->andWhere(\sprintf('(%1$s %2$s :%5$s_sequence OR (%1$s = :%5$s_sequence AND %3$s %4$s :%5$s_id))', $columns['sequence'], $sequence, $columns['id'], $id, $name))
                    ->setParameter($name . '_sequence', $position[0], ParameterType::INTEGER)
                    ->setParameter($name . '_id', $position[1]);
            }
        }
    }

    /**
     * @param array<string, string>      $columns
     * @param list<array<string, mixed>> $rows
     *
     * @return list<Row>
     */
    private function rows(array $columns, array $rows): array
    {
        return array_map(static function (array $row) use ($columns): array {
            $values = [];
            foreach ($columns as $field => $column) {
                $values[$field] = $row[$column];
            }

            return $values;
        }, $rows);
    }
}
