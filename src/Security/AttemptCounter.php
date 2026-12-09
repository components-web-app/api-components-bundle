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
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Clock\ClockInterface;
use Silverback\ApiComponentsBundle\Security\Entity\AttemptCount;

final readonly class AttemptCounter
{
    public const int KEEP_SECONDS = 86400;
    private const string FORMAT = 'Y-m-d H:i:s';

    public function __construct(
        private ManagerRegistry $registry,
        private ClockInterface $clock,
    ) {
    }

    public function consume(string $key, int $limit, int $windowSeconds): AttemptLimit
    {
        if ($limit < 1 || $windowSeconds < 1 || $windowSeconds > self::KEEP_SECONDS) {
            throw new \InvalidArgumentException(\sprintf('An attempt limit needs a limit of at least 1 and a window of 1 to %d seconds.', self::KEEP_SECONDS));
        }
        [$connection, $table, $columns] = $this->table();
        $hash = hash('sha256', $key);
        $now = $this->now();
        $expired = $now->modify(\sprintf('-%d seconds', $windowSeconds));

        if ($this->increment($connection, $table, $columns, $hash, $limit, $now, $expired)) {
            return $this->accepted($connection, $table, $columns, $hash, $limit, $now);
        }
        $row = $this->row($connection, $table, $columns, $hash);
        if (null === $row && $this->insertOrIncrement($connection, $table, $columns, $hash, $limit, $now, $expired)) {
            return $this->accepted($connection, $table, $columns, $hash, $limit, $now);
        }
        $row ??= $this->existingRow($connection, $table, $columns, $hash);

        return new AttemptLimit(false, 0, $row['windowStart'], $row['windowStart']->modify(\sprintf('+%d seconds', $windowSeconds)));
    }

    public function refund(string $key, \DateTimeImmutable $windowStart): void
    {
        [$connection, $table, $columns] = $this->table();
        $connection->executeStatement(
            \sprintf('UPDATE %1$s SET %2$s = %2$s - 1 WHERE %3$s = ? AND %4$s = ? AND %2$s > 0', $table, $columns['count'], $columns['key'], $columns['windowStart']),
            [hash('sha256', $key), self::utc($windowStart)],
        );
    }

    /**
     * @param array{key: string, count: string, windowStart: string} $columns
     */
    private function increment(Connection $connection, string $table, array $columns, string $hash, int $limit, \DateTimeImmutable $now, \DateTimeImmutable $expired): bool
    {
        return 1 === (int) $connection->executeStatement(
            \sprintf(
                'UPDATE %1$s SET %2$s = CASE WHEN %3$s <= ? THEN 1 ELSE %2$s + 1 END, %3$s = CASE WHEN %3$s <= ? THEN ? ELSE %3$s END WHERE %4$s = ? AND (%3$s <= ? OR %2$s < ?)',
                $table,
                $columns['count'],
                $columns['windowStart'],
                $columns['key'],
            ),
            [self::utc($expired), self::utc($expired), self::utc($now), $hash, self::utc($expired), $limit],
            [ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::INTEGER],
        );
    }

    /**
     * @param array{key: string, count: string, windowStart: string} $columns
     */
    private function insertOrIncrement(Connection $connection, string $table, array $columns, string $hash, int $limit, \DateTimeImmutable $now, \DateTimeImmutable $expired): bool
    {
        try {
            $connection->insert($table, [$columns['key'] => $hash, $columns['count'] => 1, $columns['windowStart'] => self::utc($now)], [ParameterType::STRING, ParameterType::INTEGER, ParameterType::STRING]);
        } catch (UniqueConstraintViolationException) {
            return $this->increment($connection, $table, $columns, $hash, $limit, $now, $expired);
        }
        $connection->executeStatement(\sprintf('DELETE FROM %s WHERE %s < ?', $table, $columns['windowStart']), [self::utc($now->modify(\sprintf('-%d seconds', self::KEEP_SECONDS)))]);

        return true;
    }

    /**
     * @param array{key: string, count: string, windowStart: string} $columns
     */
    private function accepted(Connection $connection, string $table, array $columns, string $hash, int $limit, \DateTimeImmutable $now): AttemptLimit
    {
        $row = $this->existingRow($connection, $table, $columns, $hash);

        return new AttemptLimit(true, max(0, $limit - $row['count']), $row['windowStart'], $now);
    }

    /**
     * @param array{key: string, count: string, windowStart: string} $columns
     *
     * @return array{count: int, windowStart: \DateTimeImmutable}
     */
    private function existingRow(Connection $connection, string $table, array $columns, string $hash): array
    {
        return $this->row($connection, $table, $columns, $hash) ?? throw new \LogicException('The attempt counter row is missing.');
    }

    /**
     * @param array{key: string, count: string, windowStart: string} $columns
     *
     * @return array{count: int, windowStart: \DateTimeImmutable}|null
     */
    private function row(Connection $connection, string $table, array $columns, string $hash): ?array
    {
        $row = $connection->fetchAssociative(
            \sprintf('SELECT %s, %s FROM %s WHERE %s = ?', $columns['count'], $columns['windowStart'], $table, $columns['key']),
            [$hash],
        );
        if (false === $row) {
            return null;
        }
        $windowStart = \DateTimeImmutable::createFromFormat('!' . self::FORMAT, substr((string) $row[$columns['windowStart']], 0, 19), new \DateTimeZone('UTC'));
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
        $connection = $entityManager->getConnection();
        if ($connection->isTransactionActive()) {
            throw new \LogicException('The attempt counter must not run inside a transaction, which could roll the attempt back.');
        }
        $metadata = $entityManager->getClassMetadata(AttemptCount::class);

        return [$connection, $metadata->getTableName(), [
            'key' => $metadata->getColumnName('key'),
            'count' => $metadata->getColumnName('count'),
            'windowStart' => $metadata->getColumnName('windowStart'),
        ]];
    }

    private function now(): \DateTimeImmutable
    {
        $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));

        return $now->setTime((int) $now->format('H'), (int) $now->format('i'), (int) $now->format('s'));
    }

    private static function utc(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format(self::FORMAT);
    }
}
