<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Security;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Clock\ClockInterface;
use Silverback\ApiComponentsBundle\Security\Entity\AttemptCount;
use Symfony\Component\RateLimiter\RateLimit;

final readonly class AttemptCounter
{
    public function __construct(
        private ManagerRegistry $registry,
        private ClockInterface $clock,
    ) {
    }

    public function consume(string $key, int $limit, int $windowSeconds): RateLimit
    {
        [$connection, $table, $columns] = $this->table();
        $now = $this->now();
        $expired = $now->modify(\sprintf('-%d seconds', $windowSeconds));

        if ($this->increment($connection, $table, $columns, $key, $limit, $now, $expired) || $this->insertOrIncrement($connection, $table, $columns, $key, $limit, $now, $expired)) {
            $row = $this->row($connection, $table, $columns, $key);

            return new RateLimit(max(0, $limit - $row['count']), $now, true, $limit);
        }

        $row = $this->row($connection, $table, $columns, $key);

        return new RateLimit(0, $row['windowStart']->modify(\sprintf('+%d seconds', $windowSeconds)), false, $limit);
    }

    public function refund(string $key): void
    {
        [$connection, $table, $columns] = $this->table();
        $connection->executeStatement(
            \sprintf('UPDATE %1$s SET %2$s = %2$s - 1 WHERE %3$s = ? AND %2$s > 0', $table, $columns['count'], $columns['key']),
            [$key],
        );
    }

    /**
     * @param array{key: string, count: string, windowStart: string} $columns
     */
    private function increment(Connection $connection, string $table, array $columns, string $key, int $limit, \DateTimeImmutable $now, \DateTimeImmutable $expired): bool
    {
        return 1 === (int) $connection->executeStatement(
            \sprintf(
                'UPDATE %1$s SET %2$s = CASE WHEN %3$s <= ? THEN 1 ELSE %2$s + 1 END, %3$s = CASE WHEN %3$s <= ? THEN ? ELSE %3$s END WHERE %4$s = ? AND (%3$s <= ? OR %2$s < ?)',
                $table,
                $columns['count'],
                $columns['windowStart'],
                $columns['key'],
            ),
            [$expired, $expired, $now, $key, $expired, $limit],
            [Types::DATETIME_IMMUTABLE, Types::DATETIME_IMMUTABLE, Types::DATETIME_IMMUTABLE, ParameterType::STRING, Types::DATETIME_IMMUTABLE, ParameterType::INTEGER],
        );
    }

    /**
     * @param array{key: string, count: string, windowStart: string} $columns
     */
    private function insertOrIncrement(Connection $connection, string $table, array $columns, string $key, int $limit, \DateTimeImmutable $now, \DateTimeImmutable $expired): bool
    {
        return $this->insert($connection, $table, $columns, $key, $now) || $this->increment($connection, $table, $columns, $key, $limit, $now, $expired);
    }

    /**
     * @param array{key: string, count: string, windowStart: string} $columns
     */
    private function insert(Connection $connection, string $table, array $columns, string $key, \DateTimeImmutable $now): bool
    {
        try {
            $connection->transactional(static fn (Connection $connection): int|string => $connection->insert(
                $table,
                [$columns['key'] => $key, $columns['count'] => 1, $columns['windowStart'] => $now],
                [$columns['key'] => ParameterType::STRING, $columns['count'] => ParameterType::INTEGER, $columns['windowStart'] => Types::DATETIME_IMMUTABLE],
            ));
        } catch (UniqueConstraintViolationException) {
            return false;
        }

        return true;
    }

    /**
     * @param array{key: string, count: string, windowStart: string} $columns
     *
     * @return array{count: int, windowStart: \DateTimeImmutable}
     */
    private function row(Connection $connection, string $table, array $columns, string $key): array
    {
        $row = $connection->fetchAssociative(
            \sprintf('SELECT %s, %s FROM %s WHERE %s = ?', $columns['count'], $columns['windowStart'], $table, $columns['key']),
            [$key],
        );
        \assert(\is_array($row));
        $windowStart = $connection->convertToPHPValue($row[$columns['windowStart']], Types::DATETIME_IMMUTABLE);
        \assert($windowStart instanceof \DateTimeImmutable);

        return ['count' => (int) $row[$columns['count']], 'windowStart' => $windowStart];
    }

    /**
     * @return array{Connection, string, array{key: string, count: string, windowStart: string}}
     */
    private function table(): array
    {
        $entityManager = $this->registry->getManagerForClass(AttemptCount::class);
        \assert($entityManager instanceof EntityManagerInterface);
        $metadata = $entityManager->getClassMetadata(AttemptCount::class);

        return [$entityManager->getConnection(), $metadata->getTableName(), [
            'key' => $metadata->getColumnName('key'),
            'count' => $metadata->getColumnName('count'),
            'windowStart' => $metadata->getColumnName('windowStart'),
        ]];
    }

    private function now(): \DateTimeImmutable
    {
        $now = $this->clock->now();

        return $now->setTime((int) $now->format('H'), (int) $now->format('i'), (int) $now->format('s'));
    }
}
