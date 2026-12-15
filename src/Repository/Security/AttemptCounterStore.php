<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Repository\Security;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Silverback\ApiComponentsBundle\Entity\Security\AttemptCount;

final readonly class AttemptCounterStore
{
    private const string FORMAT = 'Y-m-d H:i:s';

    public function __construct(private ManagerRegistry $registry)
    {
    }

    public function isInTransaction(): bool
    {
        return $this->entityManager()->getConnection()->isTransactionActive();
    }

    public function increment(string $key, int $limit, \DateTimeImmutable $now, \DateTimeImmutable $expired): bool
    {
        [$connection, $table, $columns] = $this->table();

        return 1 === (int) $connection->executeStatement(
            \sprintf(
                'UPDATE %1$s SET %2$s = CASE WHEN %3$s <= ? THEN 1 ELSE %2$s + 1 END, %3$s = CASE WHEN %3$s <= ? THEN ? ELSE %3$s END WHERE %4$s = ? AND (%3$s <= ? OR %2$s < ?)',
                $table,
                $columns['count'],
                $columns['windowStart'],
                $columns['key'],
            ),
            [self::utc($expired), self::utc($expired), self::utc($now), self::hash($key), self::utc($expired), $limit],
            [ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::INTEGER],
        );
    }

    public function insertFirst(string $key, \DateTimeImmutable $now): bool
    {
        [$connection, $table, $columns] = $this->table();
        try {
            $connection->insert($table, [$columns['key'] => self::hash($key), $columns['count'] => 1, $columns['windowStart'] => self::utc($now)], [ParameterType::STRING, ParameterType::INTEGER, ParameterType::STRING]);
        } catch (UniqueConstraintViolationException) {
            return false;
        }

        return true;
    }

    public function deleteWindowsStartedBefore(\DateTimeImmutable $cutoff): void
    {
        [$connection, $table, $columns] = $this->table();
        $connection->executeStatement(\sprintf('DELETE FROM %s WHERE %s < ?', $table, $columns['windowStart']), [self::utc($cutoff)]);
    }

    /**
     * @return array{count: int, windowStart: \DateTimeImmutable}|null
     */
    public function find(string $key): ?array
    {
        [$connection, $table, $columns] = $this->table();
        $row = $connection->fetchAssociative(
            \sprintf('SELECT %s, %s FROM %s WHERE %s = ?', $columns['count'], $columns['windowStart'], $table, $columns['key']),
            [self::hash($key)],
        );
        if (false === $row) {
            return null;
        }
        $windowStart = \DateTimeImmutable::createFromFormat('!' . self::FORMAT, substr((string) $row[$columns['windowStart']], 0, 19), new \DateTimeZone('UTC'));
        \assert($windowStart instanceof \DateTimeImmutable);

        return ['count' => (int) $row[$columns['count']], 'windowStart' => $windowStart];
    }

    public function refund(string $key, \DateTimeImmutable $windowStart): void
    {
        [$connection, $table, $columns] = $this->table();
        $connection->executeStatement(
            \sprintf('UPDATE %1$s SET %2$s = %2$s - 1 WHERE %3$s = ? AND %4$s = ? AND %2$s > 0', $table, $columns['count'], $columns['key'], $columns['windowStart']),
            [self::hash($key), self::utc($windowStart)],
        );
    }

    public function delete(string ...$keys): void
    {
        $this->entityManager()->createQuery(\sprintf('DELETE FROM %s a WHERE a.key IN (:keys)', AttemptCount::class))
            ->setParameter('keys', array_map(self::hash(...), array_values($keys)))
            ->execute();
    }

    /**
     * @return array{Connection, string, array{key: string, count: string, windowStart: string}}
     */
    private function table(): array
    {
        $entityManager = $this->entityManager();
        $metadata = $entityManager->getClassMetadata(AttemptCount::class);

        return [$entityManager->getConnection(), $metadata->getTableName(), [
            'key' => $metadata->getColumnName('key'),
            'count' => $metadata->getColumnName('count'),
            'windowStart' => $metadata->getColumnName('windowStart'),
        ]];
    }

    private function entityManager(): EntityManagerInterface
    {
        $entityManager = $this->registry->getManagerForClass(AttemptCount::class);
        \assert($entityManager instanceof EntityManagerInterface);

        return $entityManager;
    }

    private static function hash(string $key): string
    {
        return hash('sha256', $key);
    }

    private static function utc(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format(self::FORMAT);
    }
}
