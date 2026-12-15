<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Helper\AuditLog\Forwarding;

use Psr\Log\LoggerInterface;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLog;

final readonly class AuditLogForwarder
{
    public const string CHANNEL = 'cwa_audit';

    public function __construct(
        private LoggerInterface $channel,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * @param array<string, mixed> $entry
     */
    public function forward(array $entry): void
    {
        $outcome = \is_string($entry['outcome'] ?? null) ? $entry['outcome'] : AuditLog::SUCCESS;
        $event = \is_string($entry['event'] ?? null) ? $entry['event'] : '';
        try {
            $message = \sprintf('Audit log: %s %s', $event, $outcome);
            AuditLog::FAILURE === $outcome ? $this->channel->warning($message, $entry) : $this->channel->info($message, $entry);
        } catch (\RuntimeException $exception) {
            $this->logger?->error('The audit log entry {event} could not be forwarded: {message}', ['event' => $event, 'message' => $exception->getMessage(), 'exception' => $exception]);
        }
    }
}
