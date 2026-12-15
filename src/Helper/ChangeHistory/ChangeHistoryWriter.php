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

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DBALException;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use Silverback\ApiComponentsBundle\ChangeHistory\Entity\ChangeHistoryEntry;

/**
 * @phpstan-import-type Change from ChangeHistoryRecorder
 */
final readonly class ChangeHistoryWriter
{
    public const string MERGE_WINDOW = '-15 minutes';

    public function __construct(
        private ManagerRegistry $registry,
        private ClockInterface $clock,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * @param list<Change>                                                                    $changes
     * @param array{userId: ?string, username: ?string, agentId: ?string, agentName: ?string} $author
     */
    public function write(array $changes, array $author, bool $merge): void
    {
        [$connection, $table, $columns] = $this->table();
        $now = $this->clock->now();
        try {
            foreach ($changes as $change) {
                if ($merge && ChangeHistoryRecorder::UPDATE === $change['kind'] && $this->merged($connection, $table, $columns, $change, $author, $now)) {
                    continue;
                }
                $connection->insert($table, [
                    $columns['id'] => Uuid::uuid4()->toString(),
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
                    $columns['sequence'] => self::sequence($now),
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
        } catch (DBALException $exception) {
            $this->logger?->error('The change history could not be written: {message}', ['message' => $exception->getMessage(), 'exception' => $exception]);
        }
    }

    private static function sequence(\DateTimeImmutable $now): int
    {
        static $last = 0;
        $last = max($last + 1, (int) $now->format('Uu'), (int) (microtime(true) * 1000000));

        return $last;
    }

    /**
     * @return array{Connection, string, array<string, string>}
     */
    public function table(): array
    {
        $entityManager = $this->registry->getManagerForClass(ChangeHistoryEntry::class);
        \assert($entityManager instanceof EntityManagerInterface);
        $metadata = $entityManager->getClassMetadata(ChangeHistoryEntry::class);
        $columns = [];
        foreach ($metadata->getFieldNames() as $field) {
            $columns[$field] = $metadata->getColumnName($field);
        }
        $columns['user'] = $metadata->getSingleAssociationJoinColumnName('user');

        return [$entityManager->getConnection(), $metadata->getTableName(), $columns];
    }

    /**
     * @param array<string, string>                                                           $columns
     * @param Change                                                                          $change
     * @param array{userId: ?string, username: ?string, agentId: ?string, agentName: ?string} $author
     */
    private function merged(Connection $connection, string $table, array $columns, array $change, array $author, \DateTimeImmutable $now): bool
    {
        $latest = $connection->createQueryBuilder()
            ->select($columns['id'], $columns['resourceId'], $columns['kind'], $columns['user'], $columns['username'], $columns['agentId'], $columns['changeCount'], $columns['modifiedAt'], $columns['before'], $columns['after'])
            ->from($table)
            ->where($columns['resourceIri'] . ' = :iri')
            ->setParameter('iri', $change['resourceIri'])
            ->orderBy($columns['sequence'], 'DESC')
            ->addOrderBy($columns['id'], 'DESC')
            ->setMaxResults(1)
            ->executeQuery()
            ->fetchAssociative();
        if (false === $latest || ChangeHistoryRecorder::UPDATE !== $latest[$columns['kind']] || strtolower((string) ($change['resourceId'] ?? '')) !== strtolower((string) $latest[$columns['resourceId']])) {
            return false;
        }
        $modifiedAt = $connection->convertToPHPValue($latest[$columns['modifiedAt']], Types::DATETIME_IMMUTABLE);
        $isSamePerson = null === $author['userId'] ? null === $latest[$columns['user']] && $author['username'] === $latest[$columns['username']] : strtolower($author['userId']) === strtolower((string) $latest[$columns['user']]);
        if (!$isSamePerson || $author['agentId'] !== $latest[$columns['agentId']] || $modifiedAt < $now->modify(self::MERGE_WINDOW)) {
            return false;
        }

        $before = $connection->convertToPHPValue($latest[$columns['before']], Types::JSON) ?? [];
        $after = $connection->convertToPHPValue($latest[$columns['after']], Types::JSON) ?? [];

        return 1 === $connection->executeStatement(
            \sprintf('UPDATE %1$s SET %2$s = ?, %3$s = ?, %4$s = ?, %7$s = ?, %5$s = %5$s + 1 WHERE %6$s = ? AND %5$s = ?', $table, $columns['before'], $columns['after'], $columns['modifiedAt'], $columns['changeCount'], $columns['id'], $columns['sequence']),
            [$before + ($change['before'] ?? []), array_replace($after, $change['after'] ?? []), $now, self::sequence($now), $latest[$columns['id']], $latest[$columns['changeCount']]],
            [Types::JSON, Types::JSON, Types::DATETIME_IMMUTABLE, Types::BIGINT, Types::STRING, Types::INTEGER],
        );
    }
}
