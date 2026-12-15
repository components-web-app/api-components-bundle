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

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Types\Types;
use Psr\Clock\ClockInterface;

final readonly class ChangeHistoryPurger
{
    private const int CHUNK = 500;

    public function __construct(
        private ChangeHistoryWriter $writer,
        private ClockInterface $clock,
        private mixed $maxAgeDays,
        private mixed $maxEntries,
    ) {
    }

    /**
     * @return array{expired: int, overCap: int}
     */
    public function purge(): array
    {
        $limits = new ChangeHistoryLimits($this->maxAgeDays, $this->maxEntries);
        [$connection, $table, $columns] = $this->writer->table();
        $kept = $this->latestPublishes();

        $expired = $connection->createQueryBuilder()
            ->select($columns['id'])
            ->from($table)
            ->where($columns['modifiedAt'] . ' < :cutoff')
            ->setParameter('cutoff', $this->clock->now()->modify(\sprintf('-%d days', $limits->maxAgeDays)), Types::DATETIME_IMMUTABLE)
            ->executeQuery()
            ->fetchFirstColumn();
        $deletedExpired = $this->delete(array_diff(array_map(strval(...), $expired), $kept));

        $total = (int) $connection->createQueryBuilder()->select('COUNT(*)')->from($table)->executeQuery()->fetchOne();
        $over = $total - $limits->maxEntries;
        $deletedOverCap = 0;
        if ($over > 0) {
            $oldest = $connection->createQueryBuilder()
                ->select($columns['id'])
                ->from($table)
                ->orderBy($columns['sequence'], 'ASC')
                ->addOrderBy($columns['id'], 'ASC')
                ->setMaxResults($over + \count($kept))
                ->executeQuery()
                ->fetchFirstColumn();
            $deletedOverCap = $this->delete(\array_slice(array_values(array_diff(array_map(strval(...), $oldest), $kept)), 0, $over));
        }

        return ['expired' => $deletedExpired, 'overCap' => $deletedOverCap];
    }

    /**
     * @return list<string>
     */
    private function latestPublishes(): array
    {
        [$connection, $table, $columns] = $this->writer->table();
        $rows = $connection->createQueryBuilder()
            ->select($columns['id'], $columns['resourceIri'])
            ->from($table)
            ->where($columns['kind'] . ' = :kind')
            ->setParameter('kind', ChangeHistoryRecorder::PUBLISH)
            ->orderBy($columns['sequence'], 'DESC')
            ->addOrderBy($columns['id'], 'DESC')
            ->executeQuery()
            ->fetchAllNumeric();
        $kept = [];
        foreach ($rows as [$id, $iri]) {
            $kept[$iri] ??= (string) $id;
        }

        return array_values($kept);
    }

    /**
     * @param array<string> $ids
     */
    private function delete(array $ids): int
    {
        [$connection, $table, $columns] = $this->writer->table();
        $deleted = 0;
        foreach (array_chunk(array_values($ids), self::CHUNK) as $chunk) {
            $deleted += (int) $connection->createQueryBuilder()
                ->delete($table)
                ->where($columns['id'] . ' IN (:ids)')
                ->setParameter('ids', $chunk, ArrayParameterType::STRING)
                ->executeStatement();
        }

        return $deleted;
    }
}
