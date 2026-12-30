<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Repository\Security;

use Cwa\ApiBundle\Entity\Security\IdempotencyKey;
use Cwa\ApiBundle\Helper\Idempotency\StoredIdempotencyKey;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<IdempotencyKey>
 */
class IdempotencyKeyRepository extends ServiceEntityRepository
{
    private const string FORMAT = 'Y-m-d H:i:s';
    private const array FIELDS = ['key', 'owner', 'fingerprint', 'method', 'path', 'resourceClass', 'status', 'leaseToken', 'leaseExpiresAt', 'responseStatus', 'resource', 'version', 'createdAt', 'responseHeaders', 'responseBody', 'respondedAt'];

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, IdempotencyKey::class);
    }

    public function isInTransaction(): bool
    {
        return $this->getEntityManager()->getConnection()->isTransactionActive();
    }

    /**
     * @template T
     *
     * @param \Closure(): T $write
     *
     * @return T
     */
    public function transactional(\Closure $write): mixed
    {
        return $this->getEntityManager()->getConnection()->transactional($write);
    }

    public function insert(StoredIdempotencyKey $row): bool
    {
        [$connection, $table, $columns] = $this->table();
        $values = [];
        foreach (self::FIELDS as $field) {
            $values[$columns[$field]] = self::value($row->{$field});
        }
        $sql = self::insertUnlessStoredSql($connection->getDatabasePlatform(), $table, array_keys($values), $columns['key']);

        return 1 === (int) $connection->executeStatement($sql, array_values($values), array_map(self::type(...), array_values($values)));
    }

    /**
     * @param list<string> $columns
     */
    public static function insertUnlessStoredSql(AbstractPlatform $platform, string $table, array $columns, string $keyColumn): string
    {
        $insert = \sprintf('INSERT INTO %s (%s) VALUES (%s)', $table, implode(', ', $columns), implode(', ', array_fill(0, \count($columns), '?')));

        return match (true) {
            $platform instanceof PostgreSQLPlatform, $platform instanceof SQLitePlatform => \sprintf('%s ON CONFLICT (%s) DO NOTHING', $insert, $keyColumn),
            $platform instanceof AbstractMySQLPlatform => \sprintf('%1$s ON DUPLICATE KEY UPDATE %2$s = %2$s', $insert, $keyColumn),
            default => throw new \LogicException(\sprintf('Idempotency keys cannot be stored on %s.', $platform::class)),
        };
    }

    public function findStored(string $key): ?StoredIdempotencyKey
    {
        [$connection, $table, $columns] = $this->table();
        $row = $connection->fetchAssociative(\sprintf('SELECT * FROM %s WHERE %s = ?', $table, $columns['key']), [$key]);
        if (false === $row) {
            return null;
        }
        $row = array_change_key_case($row);
        $value = static fn (string $field): mixed => $row[strtolower($columns[$field])] ?? null;

        return new StoredIdempotencyKey(
            (string) $value('key'),
            (string) $value('owner'),
            (string) $value('fingerprint'),
            (string) $value('method'),
            (string) $value('path'),
            self::nullableString($value('resourceClass')),
            (string) $value('status'),
            self::nullableString($value('leaseToken')),
            self::time($value('leaseExpiresAt')),
            self::nullableInt($value('responseStatus')),
            self::nullableString($value('resource')),
            self::nullableInt($value('version')),
            self::time($value('createdAt')) ?? throw new \LogicException('An idempotency key has no creation time.'),
            self::headers($value('responseHeaders')),
            self::nullableString($value('responseBody')),
            self::time($value('respondedAt')),
        );
    }

    public function takeOver(StoredIdempotencyKey $expired, StoredIdempotencyKey $row, \DateTimeImmutable $now): bool
    {
        [$connection, $table, $columns] = $this->table();
        $sets = [];
        $values = [];
        foreach (self::FIELDS as $field) {
            if ('key' === $field) {
                continue;
            }
            $sets[] = $columns[$field] . ' = ?';
            $values[] = self::value($row->{$field});
        }

        return 1 === (int) $connection->executeStatement(
            \sprintf('UPDATE %s SET %s WHERE %s = ? AND %s = ? AND %s = ? AND %s <= ?', $table, implode(', ', $sets), $columns['key'], $columns['leaseToken'], $columns['status'], $columns['leaseExpiresAt']),
            [...$values, $expired->key, $expired->leaseToken, StoredIdempotencyKey::IN_PROGRESS, self::utc($now)],
            [...array_map(self::type(...), $values), ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::STRING],
        );
    }

    public function complete(string $key, string $leaseToken, \DateTimeImmutable $now, int $responseStatus, ?string $resource, ?int $version): bool
    {
        [$connection, $table, $columns] = $this->table();

        return 1 === (int) $connection->executeStatement(
            \sprintf(
                'UPDATE %1$s SET %2$s = ?, %3$s = ?, %4$s = ?, %5$s = ?, %6$s = NULL, %7$s = NULL WHERE %8$s = ? AND %6$s = ? AND %2$s = ? AND %7$s > ?',
                $table,
                $columns['status'],
                $columns['responseStatus'],
                $columns['resource'],
                $columns['version'],
                $columns['leaseToken'],
                $columns['leaseExpiresAt'],
                $columns['key'],
            ),
            [StoredIdempotencyKey::COMPLETED, $responseStatus, $resource, $version, $key, $leaseToken, StoredIdempotencyKey::IN_PROGRESS, self::utc($now)],
            [ParameterType::STRING, ParameterType::INTEGER, null === $resource ? ParameterType::NULL : ParameterType::STRING, null === $version ? ParameterType::NULL : ParameterType::INTEGER, ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::STRING],
        );
    }

    /**
     * @param array<string, list<string>> $headers
     */
    public function recordResponse(string $key, \DateTimeImmutable $now, int $status, array $headers, ?string $body): bool
    {
        [$connection, $table, $columns] = $this->table();

        return 1 === (int) $connection->executeStatement(
            \sprintf('UPDATE %1$s SET %2$s = ?, %3$s = ?, %4$s = ?, %5$s = ? WHERE %6$s = ? AND %7$s = ? AND %5$s IS NULL', $table, $columns['responseStatus'], $columns['responseHeaders'], $columns['responseBody'], $columns['respondedAt'], $columns['key'], $columns['status']),
            [$status, json_encode($headers, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE), $body, self::utc($now), $key, StoredIdempotencyKey::COMPLETED],
            [ParameterType::INTEGER, ParameterType::STRING, null === $body ? ParameterType::NULL : ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::STRING],
        );
    }

    public function release(string $key, string $leaseToken): void
    {
        [$connection, $table, $columns] = $this->table();
        $connection->executeStatement(
            \sprintf('DELETE FROM %s WHERE %s = ? AND %s = ? AND %s = ?', $table, $columns['key'], $columns['leaseToken'], $columns['status']),
            [$key, $leaseToken, StoredIdempotencyKey::IN_PROGRESS],
        );
    }

    public function deleteIfCreatedBefore(string $key, \DateTimeImmutable $cutoff): void
    {
        [$connection, $table, $columns] = $this->table();
        $connection->executeStatement(\sprintf('DELETE FROM %s WHERE %s = ? AND %s < ?', $table, $columns['key'], $columns['createdAt']), [$key, self::utc($cutoff)]);
    }

    public function deleteCreatedBefore(\DateTimeImmutable $cutoff): int
    {
        [$connection, $table, $columns] = $this->table();

        return (int) $connection->executeStatement(\sprintf('DELETE FROM %s WHERE %s < ?', $table, $columns['createdAt']), [self::utc($cutoff)]);
    }

    /**
     * @return array{Connection, string, array<string, string>}
     */
    private function table(): array
    {
        $metadata = $this->getClassMetadata();
        $columns = [];
        foreach (self::FIELDS as $field) {
            $columns[$field] = $metadata->getColumnName($field);
        }

        return [$this->getEntityManager()->getConnection(), $metadata->getTableName(), $columns];
    }

    private static function value(mixed $value): mixed
    {
        return match (true) {
            $value instanceof \DateTimeImmutable => self::utc($value),
            \is_array($value) => json_encode($value, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE),
            default => $value,
        };
    }

    /**
     * @return array<string, list<string>>|null
     */
    private static function headers(mixed $value): ?array
    {
        if (null === $value) {
            return null;
        }
        $headers = json_decode((string) $value, true, 512, \JSON_THROW_ON_ERROR);

        return \is_array($headers) ? $headers : null;
    }

    private static function type(mixed $value): ParameterType
    {
        return match (true) {
            null === $value => ParameterType::NULL,
            \is_int($value) => ParameterType::INTEGER,
            default => ParameterType::STRING,
        };
    }

    private static function utc(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format(self::FORMAT);
    }

    private static function time(mixed $value): ?\DateTimeImmutable
    {
        if (null === $value) {
            return null;
        }
        $time = \DateTimeImmutable::createFromFormat('!' . self::FORMAT, substr((string) $value, 0, 19), new \DateTimeZone('UTC'));
        \assert($time instanceof \DateTimeImmutable);

        return $time;
    }

    private static function nullableString(mixed $value): ?string
    {
        return null === $value ? null : (string) $value;
    }

    private static function nullableInt(mixed $value): ?int
    {
        return null === $value ? null : (int) $value;
    }
}
