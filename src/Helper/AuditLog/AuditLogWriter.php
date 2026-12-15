<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Helper\AuditLog;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DBALException;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use Silverback\ApiComponentsBundle\Entity\AuditLog\AuditLogEntry;

final readonly class AuditLogWriter
{
    public function __construct(
        private ManagerRegistry $registry,
        private ClockInterface $clock,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function write(AuditLogRecord $record): ?WrittenAuditLogEntry
    {
        try {
            [$connection, $table, $columns] = $this->table();
            $now = self::utc($this->clock->now());
            $id = Uuid::uuid4()->toString();
            $record = self::stored($record);
            $insert = static fn (Connection $connection): int|string => $connection->insert($table, [
                $columns['id'] => $id,
                $columns['sequence'] => self::sequence($now),
                $columns['createdAt'] => $now,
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
        } catch (DBALException $exception) {
            $this->logger?->error('The audit log entry {event} could not be written: {message}', ['event' => $record->event, 'message' => $exception->getMessage(), 'exception' => $exception]);

            return null;
        }

        return new WrittenAuditLogEntry($id, $now, $record, $inTransaction);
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

    public static function utc(\DateTimeImmutable $time): \DateTimeImmutable
    {
        return $time->setTimezone(new \DateTimeZone('UTC'));
    }

    private static function stored(AuditLogRecord $record): AuditLogRecord
    {
        return new AuditLogRecord(
            event: $record->event,
            outcome: $record->outcome,
            reason: $record->reason,
            actorId: $record->actorId,
            actorUsername: self::cut($record->actorUsername, 255),
            assistantId: $record->assistantId,
            assistantName: self::cut($record->assistantName, 100),
            targetIri: self::cut($record->targetIri, 500),
            targetType: self::cut($record->targetType, 100),
            clientAddress: self::cut($record->clientAddress, 45),
            userAgent: self::cut($record->userAgent, 255),
            attemptFingerprint: $record->attemptFingerprint,
            targetLabel: self::cut($record->targetLabel, 255),
            source: $record->source,
            roles: $record->roles,
            impersonatorId: $record->impersonatorId,
            impersonatorUsername: self::cut($record->impersonatorUsername, 255),
        );
    }

    private static function cut(?string $value, int $length): ?string
    {
        return null === $value ? null : mb_substr($value, 0, $length);
    }

    private static function sequence(\DateTimeImmutable $now): int
    {
        static $last = 0;
        $last = max($last + 1, (int) $now->format('Uu'), (int) (microtime(true) * 1000000));

        return $last;
    }
}
