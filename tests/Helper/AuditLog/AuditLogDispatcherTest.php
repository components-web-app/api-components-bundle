<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Helper\AuditLog;

use ApiPlatform\Metadata\IriConverterInterface;
use Cwa\ApiBundle\Factory\AuditLog\AuditLogAlertEmailFactory;
use Cwa\ApiBundle\Helper\AuditLog\Alert\AuditLogAlerter;
use Cwa\ApiBundle\Helper\AuditLog\Alert\AuditLogAlertMailer;
use Cwa\ApiBundle\Helper\AuditLog\AuditLog;
use Cwa\ApiBundle\Helper\AuditLog\AuditLogDispatcher;
use Cwa\ApiBundle\Helper\AuditLog\AuditLogFilters;
use Cwa\ApiBundle\Helper\AuditLog\AuditLogRecord;
use Cwa\ApiBundle\Helper\AuditLog\AuditLogUpdatePublisher;
use Cwa\ApiBundle\Helper\AuditLog\Forwarding\AuditLogForwarder;
use Cwa\ApiBundle\Helper\AuditLog\WrittenAuditLogEntry;
use Cwa\ApiBundle\Helper\RefererUrlResolver;
use Cwa\ApiBundle\Mercure\MercureAuthorization;
use Cwa\ApiBundle\Repository\User\UserRepositoryInterface;
use Cwa\ApiBundle\Security\AdminRoles;
use Cwa\ApiBundle\Security\ClientIpAddressResolver;
use Cwa\ApiBundle\Tests\Security\AttemptCounterDatabase;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\LogRecord;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Role\RoleHierarchy;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class AuditLogDispatcherTest extends TestCase
{
    use AuditLogDatabaseTrait;

    private const string ALICE = '0a5c2f2e-7f39-4a8f-9d36-1d8a2b6e2c11';

    private TestHandler $forwarded;
    private TestHandler $errors;

    protected function setUp(): void
    {
        $this->setUpAuditLogDatabase();
        $this->forwarded = new TestHandler();
        $this->errors = new TestHandler();
    }

    public function test_the_writer_returns_the_stored_entry_cut_to_its_columns_and_whether_a_transaction_was_open(): void
    {
        $written = $this->writer()->write(new AuditLogRecord(AuditLog::SIGN_IN, userAgent: str_repeat('a', 300), roles: [['A'], ['B']]));
        [$connection] = $this->store()->table();
        $connection->beginTransaction();
        $inside = $this->writer()->write(new AuditLogRecord(AuditLog::SIGN_OUT));
        $connection->commit();

        self::assertInstanceOf(WrittenAuditLogEntry::class, $written);
        self::assertSame([(string) $this->rows()[0]['id'], '2026-12-01 12:00:00', 'UTC', 255, [['A'], ['B']], false], [$written->id, $written->createdAt->format('Y-m-d H:i:s'), $written->createdAt->getTimezone()->getName(), mb_strlen((string) $written->record->userAgent), $written->record->roles, $written->inTransaction]);
        self::assertTrue($inside?->inTransaction);
    }

    public function test_a_write_that_fails_returns_nothing(): void
    {
        [$connection, $table] = $this->store()->table();
        $connection->executeStatement('DROP TABLE ' . $table);

        self::assertNull($this->writer()->write(new AuditLogRecord(AuditLog::SIGN_IN)));
    }

    public function test_the_existing_ids_are_those_stored(): void
    {
        $written = $this->writer()->write(new AuditLogRecord(AuditLog::SIGN_IN));

        self::assertSame([], $this->store()->existingIds([]));
        self::assertSame([$written?->id], $this->store()->existingIds([(string) $written?->id, 'f0000000-0000-4000-8000-000000000000']));
    }

    public function test_the_entry_forwarded_is_the_entry_the_list_returns(): void
    {
        $dispatcher = $this->dispatcher();
        $log = $this->auditLog($dispatcher);
        $log->record(AuditLog::USER_DELETED, targetIri: '/users/' . self::ALICE);

        $dispatcher->dispatch();

        self::assertSame([$this->reader()->list(new AuditLogFilters(), 1)['entries'][0]], array_map(static fn (LogRecord $record): array => $record->context, $this->forwarded->getRecords()));
    }

    public function test_entries_are_held_until_dispatched_and_dispatched_once(): void
    {
        $dispatcher = $this->dispatcher();
        $dispatcher->queue($this->written(AuditLog::USER_CREATED));

        self::assertSame([], $this->forwarded->getRecords());
        $dispatcher->dispatch();
        $dispatcher->dispatch();
        $dispatcher->reset();

        self::assertSame([AuditLog::USER_CREATED], $this->events());
        self::assertSame([], $this->errors->getRecords());
    }

    public function test_a_reset_drops_what_is_held_without_forwarding_or_alerting(): void
    {
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::never())->method('send');
        $dispatcher = $this->dispatcher($mailer);
        $dispatcher->queue($this->written(AuditLog::TWO_FACTOR_RESET, '/users/' . self::ALICE));

        $dispatcher->reset();
        $dispatcher->dispatch();

        self::assertSame([], $this->events());
    }

    public function test_a_reset_that_drops_entries_warns_with_their_count_and_events_only(): void
    {
        $dispatcher = $this->dispatcher();
        $dispatcher->queue($this->written(AuditLog::TWO_FACTOR_RESET, '/users/' . self::ALICE));
        $dispatcher->queue($this->written(AuditLog::USER_CREATED));

        $dispatcher->reset();
        $dispatcher->reset();

        $records = $this->errors->getRecords();
        self::assertCount(1, $records);
        self::assertSame(Level::Warning, $records[0]->level);
        self::assertSame(['count' => 2, 'events' => AuditLog::TWO_FACTOR_RESET . ', ' . AuditLog::USER_CREATED], $records[0]->context);
        self::assertStringNotContainsString(self::ALICE, $records[0]->message);
    }

    public function test_an_entry_written_in_a_transaction_is_forwarded_only_if_it_was_committed(): void
    {
        $dispatcher = $this->dispatcher();
        [$connection] = $this->store()->table();
        $dispatcher->queue($this->written(AuditLog::USER_CREATED));
        $connection->beginTransaction();
        $dispatcher->queue($this->written(AuditLog::USER_DELETED));
        $connection->rollBack();
        $connection->beginTransaction();
        $dispatcher->queue($this->written(AuditLog::USER_ENABLED));
        $connection->commit();

        $dispatcher->dispatch();

        self::assertSame([AuditLog::USER_CREATED, AuditLog::USER_ENABLED], $this->events());
    }

    public function test_entries_from_a_transaction_are_dropped_and_logged_when_the_store_cannot_be_read(): void
    {
        $dispatcher = $this->dispatcher();
        $dispatcher->queue($this->written(AuditLog::USER_CREATED));
        [$connection] = $this->store()->table();
        $connection->beginTransaction();
        $dispatcher->queue($this->written(AuditLog::USER_DELETED));
        $connection->commit();
        [, $table] = $this->store()->table();
        $connection->executeStatement('DROP TABLE ' . $table);

        $dispatcher->dispatch();

        self::assertSame([AuditLog::USER_CREATED], $this->events());
        self::assertTrue($this->errors->hasErrorThatContains('The audit log entries written inside a transaction were not forwarded'));
    }

    public function test_a_dispatched_entry_is_checked_against_the_alert_rules(): void
    {
        $sent = [];
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::once())->method('send')->willReturnCallback(static function ($email) use (&$sent): void {
            $sent[] = $email;
        });
        $dispatcher = $this->dispatcher($mailer);
        $dispatcher->queue($this->written(AuditLog::TWO_FACTOR_RESET, '/users/' . self::ALICE));

        $dispatcher->dispatch();

        self::assertSame(AuditLogAlerter::TWO_FACTOR_RESET, $sent[0]->getContext()['rule']);
        self::assertSame('/users/' . self::ALICE, $sent[0]->getContext()['entry']['target']['@id']);
    }

    public function test_an_update_is_published_only_once_an_entry_was_stored(): void
    {
        $published = 0;
        $dispatcher = $this->dispatcher(updates: $this->updates($published));
        [$connection] = $this->store()->table();
        $connection->beginTransaction();
        $dispatcher->queue($this->written(AuditLog::USER_DELETED));
        $connection->rollBack();

        $dispatcher->dispatch();
        $dispatcher->dispatch();
        self::assertSame(0, $published);

        $dispatcher->queue($this->written(AuditLog::USER_CREATED));
        $dispatcher->queue($this->written(AuditLog::USER_ENABLED));
        $dispatcher->dispatch();
        self::assertSame(1, $published);
    }

    private function updates(int &$published): AuditLogUpdatePublisher
    {
        $authorization = $this->createStub(MercureAuthorization::class);
        $authorization->method('getAuditLogTopic')->willReturn('https://example.com/_/audit_log_entries');
        $hub = $this->createStub(HubInterface::class);
        $hub->method('publish')->willReturnCallback(static function () use (&$published): string {
            ++$published;

            return 'id';
        });

        return new AuditLogUpdatePublisher($authorization, $hub, AttemptCounterDatabase::inMemoryCounter());
    }

    /**
     * @return list<string>
     */
    private function events(): array
    {
        return array_map(static fn (LogRecord $record): string => $record->context['event'], $this->forwarded->getRecords());
    }

    private function written(string $event, ?string $targetIri = null): WrittenAuditLogEntry
    {
        $written = $this->writer()->write(new AuditLogRecord($event, targetIri: $targetIri, targetType: null === $targetIri ? null : 'User'));
        \assert(null !== $written);

        return $written;
    }

    private function auditLog(AuditLogDispatcher $dispatcher): AuditLog
    {
        return new AuditLog($this->writer(), new TokenStorage(), new RequestStack(), new ClientIpAddressResolver(), $this->createStub(IriConverterInterface::class), bin2hex(random_bytes(16)), $dispatcher);
    }

    private function dispatcher(?MailerInterface $mailer = null, ?AuditLogUpdatePublisher $updates = null): AuditLogDispatcher
    {
        $roleHierarchy = new RoleHierarchy(AdminRoles::HIERARCHY);
        $alertMailer = new AuditLogAlertMailer($mailer ?? $this->createStub(MailerInterface::class), new AuditLogAlertEmailFactory(new Environment(new ArrayLoader())), new RefererUrlResolver(new RequestStack()), $this->createStub(UserRepositoryInterface::class), $roleHierarchy, ['ops@example.com']);

        return new AuditLogDispatcher(
            $this->store(),
            $this->reader(),
            new AuditLogForwarder(new Logger(AuditLogForwarder::CHANNEL, [$this->forwarded])),
            new AuditLogAlerter(AttemptCounterDatabase::inMemoryCounter(), $roleHierarchy, $alertMailer),
            new Logger('app', [$this->errors]),
            $updates,
        );
    }
}
