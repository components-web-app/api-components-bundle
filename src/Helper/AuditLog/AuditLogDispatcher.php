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
use Psr\Log\LoggerInterface;
use Silverback\ApiComponentsBundle\Helper\AuditLog\Alert\AuditLogAlerter;
use Silverback\ApiComponentsBundle\Helper\AuditLog\Forwarding\AuditLogForwarder;
use Silverback\ApiComponentsBundle\Repository\AuditLog\AuditLogEntryRepository;
use Symfony\Contracts\Service\ResetInterface;

final class AuditLogDispatcher implements ResetInterface
{
    /** @var list<WrittenAuditLogEntry> */
    private array $queue = [];

    public function __construct(
        private readonly AuditLogEntryRepository $store,
        private readonly AuditLogReader $reader,
        private readonly AuditLogForwarder $forwarder,
        private readonly AuditLogAlerter $alerter,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    public function queue(WrittenAuditLogEntry $entry): void
    {
        $this->queue[] = $entry;
    }

    public function dispatch(): void
    {
        $queue = $this->queue;
        $this->queue = [];
        if ([] === $queue) {
            return;
        }
        $inTransaction = array_values(array_map(static fn (WrittenAuditLogEntry $entry): string => $entry->id, array_filter($queue, static fn (WrittenAuditLogEntry $entry): bool => $entry->inTransaction)));
        try {
            $existing = $this->store->existingIds($inTransaction);
        } catch (DBALException $exception) {
            $this->logger?->error('The audit log entries written inside a transaction were not forwarded, because whether they were committed could not be read: {message}', ['message' => $exception->getMessage(), 'exception' => $exception]);
            $existing = [];
        }
        foreach ($queue as $entry) {
            if (!$entry->inTransaction || \in_array($entry->id, $existing, true)) {
                $normalized = $this->reader->normalize($entry);
                $this->forwarder->forward($normalized);
                $this->alerter->alert($entry, $normalized);
            }
        }
    }

    public function reset(): void
    {
        if ([] !== $this->queue) {
            $this->logger?->warning('{count} audit log entries were not forwarded or alerted, because no terminate or worker event ran before the services were reset: {events}', [
                'count' => \count($this->queue),
                'events' => implode(', ', array_map(static fn (WrittenAuditLogEntry $entry): string => $entry->record->event, $this->queue)),
            ]);
        }
        $this->queue = [];
    }
}
