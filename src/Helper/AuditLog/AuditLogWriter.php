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

use Doctrine\DBAL\Exception as DBALException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use Silverback\ApiComponentsBundle\Repository\AuditLog\AuditLogEntryRepository;

final readonly class AuditLogWriter
{
    public function __construct(
        private AuditLogEntryRepository $store,
        private ClockInterface $clock,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function write(AuditLogRecord $record): ?WrittenAuditLogEntry
    {
        try {
            $now = AuditLogEntryRepository::utc($this->clock->now());
            $id = Uuid::uuid4()->toString();
            $record = self::stored($record);
            $inTransaction = $this->store->insert($id, self::sequence($now), $now, $record);
        } catch (DBALException $exception) {
            $this->logger?->error('The audit log entry {event} could not be written: {message}', ['event' => $record->event, 'message' => $exception->getMessage(), 'exception' => $exception]);

            return null;
        }

        return new WrittenAuditLogEntry($id, $now, $record, $inTransaction);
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
