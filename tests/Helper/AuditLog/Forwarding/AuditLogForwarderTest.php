<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Helper\AuditLog\Forwarding;

use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\LogRecord;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Helper\AuditLog\Forwarding\AuditLogForwarder;

final class AuditLogForwarderTest extends TestCase
{
    private const array ENTRY = ['id' => 'e1', 'event' => 'sign_in', 'outcome' => 'success', 'target' => ['@id' => '/users/1', 'type' => 'User', 'label' => 'alice']];

    public function test_a_success_is_one_info_record_with_the_entry_as_its_context(): void
    {
        $handler = new TestHandler();

        new AuditLogForwarder(new Logger(AuditLogForwarder::CHANNEL, [$handler]))->forward(self::ENTRY);

        self::assertCount(1, $handler->getRecords());
        $record = $handler->getRecords()[0];
        self::assertSame([Level::Info, 'cwa_audit', 'Audit log: sign_in success', self::ENTRY], [$record->level, $record->channel, $record->message, $record->context]);
    }

    public function test_a_failure_is_a_warning(): void
    {
        $handler = new TestHandler();

        new AuditLogForwarder(new Logger(AuditLogForwarder::CHANNEL, [$handler]))->forward(['event' => 'sign_in', 'outcome' => 'failure']);

        self::assertSame([Level::Warning, 'Audit log: sign_in failure'], [$handler->getRecords()[0]->level, $handler->getRecords()[0]->message]);
    }

    public function test_an_entry_without_an_event_or_outcome_is_still_forwarded(): void
    {
        $handler = new TestHandler();

        new AuditLogForwarder(new Logger(AuditLogForwarder::CHANNEL, [$handler]))->forward(['outcome' => 7]);

        self::assertSame([Level::Info, 'Audit log:  success'], [$handler->getRecords()[0]->level, $handler->getRecords()[0]->message]);
    }

    public function test_a_handler_that_fails_to_send_is_logged_and_never_thrown(): void
    {
        $errors = new TestHandler();
        $failing = new class extends AbstractProcessingHandler {
            protected function write(LogRecord $record): void
            {
                throw new \UnexpectedValueException('The syslog socket is closed.');
            }
        };

        new AuditLogForwarder(new Logger(AuditLogForwarder::CHANNEL, [$failing]), new Logger('app', [$errors]))->forward(self::ENTRY);

        self::assertCount(1, $errors->getRecords());
        $record = $errors->getRecords()[0];
        self::assertSame(Level::Error, $record->level);
        self::assertSame('The audit log entry {event} could not be forwarded: {message}', $record->message);
        self::assertSame(['sign_in', 'The syslog socket is closed.'], [$record->context['event'], $record->context['message']]);
        self::assertInstanceOf(\UnexpectedValueException::class, $record->context['exception']);
    }

    public function test_a_failure_with_no_logger_is_swallowed(): void
    {
        $failing = new class extends AbstractProcessingHandler {
            protected function write(LogRecord $record): void
            {
                throw new \RuntimeException('Unreachable.');
            }
        };

        new AuditLogForwarder(new Logger(AuditLogForwarder::CHANNEL, [$failing]))->forward(self::ENTRY);

        $this->addToAssertionCount(1);
    }

    public function test_an_error_that_is_not_a_transport_failure_propagates(): void
    {
        $failing = new class extends AbstractProcessingHandler {
            protected function write(LogRecord $record): void
            {
                throw new \LogicException('A misconfigured handler.');
            }
        };

        $this->expectException(\LogicException::class);
        new AuditLogForwarder(new Logger(AuditLogForwarder::CHANNEL, [$failing]))->forward(self::ENTRY);
    }
}
