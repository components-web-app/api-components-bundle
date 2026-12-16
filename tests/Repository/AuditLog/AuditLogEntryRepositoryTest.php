<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Repository\AuditLog;

use ApiPlatform\Metadata\IriConverterInterface;
use Doctrine\DBAL\Exception\TableNotFoundException;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Silverback\ApiComponentsBundle\Command\PurgeAuditLogCommand;
use Silverback\ApiComponentsBundle\Entity\AuditLog\AuditLogEntry;
use Silverback\ApiComponentsBundle\Entity\Core\SiteConfigParameter;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLog;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLogFilters;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLogLimits;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLogPurger;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLogReader;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLogRecord;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLogWriter;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Security\AssistantToken;
use Silverback\ApiComponentsBundle\Security\ClientIpAddressResolver;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\Tests\Helper\AuditLog\AuditLogDatabaseTrait;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

final class AuditLogEntryRepositoryTest extends TestCase
{
    use AuditLogDatabaseTrait;

    private const string ALICE = '0a5c2f2e-7f39-4a8f-9d36-1d8a2b6e2c11';
    private const string BOB = '6d2a0e1c-4b8a-4f3e-8e2d-9c5b7a1f3e22';

    protected function setUp(): void
    {
        $this->setUpAuditLogDatabase();
    }

    public function test_an_entry_is_written_with_every_field_and_values_cut_to_their_columns(): void
    {
        $this->writer()->write(new AuditLogRecord(
            AuditLog::SIGN_IN,
            AuditLog::FAILURE,
            'invalid_credentials',
            self::ALICE,
            str_repeat('a', 300),
            'b1a2c3d4-0000-4000-8000-000000000001',
            str_repeat('n', 120),
            '/users/' . self::ALICE,
            'User',
            '2001:db8::1',
            str_repeat('u', 400),
            str_repeat('f', 64),
            str_repeat('l', 300),
            AuditLog::SOURCE_USER,
            impersonatorId: self::BOB,
            impersonatorUsername: str_repeat('i', 300),
        ));

        $row = $this->rows()[0];
        self::assertSame([self::BOB, str_repeat('i', 255)], [$row['impersonator_id'], $row['impersonator_username']]);
        self::assertSame(255, \strlen($row['target_label']));
        self::assertSame('user', $row['source']);
        self::assertSame('sign_in', $row['event']);
        self::assertSame('failure', $row['outcome']);
        self::assertSame('invalid_credentials', $row['reason']);
        self::assertSame(self::ALICE, $row['actor_id']);
        self::assertSame(255, \strlen($row['actor_username']));
        self::assertSame(100, \strlen($row['assistant_name']));
        self::assertSame(255, \strlen($row['user_agent']));
        self::assertSame('2001:db8::1', $row['client_address']);
        self::assertSame('2026-12-01 12:00:00', substr((string) $row['created_at'], 0, 19));
    }

    public function test_the_source_is_the_console_an_assistant_a_user_or_anonymous_and_the_label_the_target_name(): void
    {
        $tokens = new TokenStorage();
        $requests = new RequestStack();
        $iriConverter = $this->createStub(IriConverterInterface::class);
        $iriConverter->method('getIriFromResource')->willReturn('/users/' . self::ALICE);
        $log = new AuditLog($this->writer(), $tokens, $requests, new ClientIpAddressResolver(), $iriConverter, bin2hex(random_bytes(16)));
        $user = new User();
        $user->setUsername('alice');
        $parameter = new SiteConfigParameter()->setKey('siteTitle');

        $log->record(AuditLog::USER_CREATED, $user);
        $requests->push(Request::create('/'));
        $log->record(AuditLog::SIGN_IN, $user, AuditLog::FAILURE);
        $tokens->setToken(new UsernamePasswordToken($user, 'main', ['ROLE_USER']));
        $log->record(AuditLog::SITE_SETTING_CHANGED, $parameter);
        $tokens->setToken(new AssistantToken($user, 'assistant', ['ROLE_USER']));
        $log->record(AuditLog::SIGN_OUT, new \stdClass());

        self::assertSame([
            ['user_created', 'console', 'alice'],
            ['sign_in', 'anonymous', 'alice'],
            ['site_setting_changed', 'user', 'siteTitle'],
            ['sign_out', 'assistant', null],
        ], array_map(static fn (array $row): array => [$row['event'], $row['source'], $row['target_label']], $this->rows()));
    }

    public function test_a_failed_write_is_logged_and_never_thrown(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<array{string, string}> */
            public array $records = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->records[] = [(string) $level, (string) $message];
            }
        };
        [$connection, $table] = $this->store()->table();
        $connection->executeStatement('DROP TABLE ' . $table);

        new AuditLogWriter($this->store(), $this->clock, $logger)->write(new AuditLogRecord(AuditLog::SIGN_IN));

        self::assertSame([['error', 'The audit log entry {event} could not be written: {message}']], $logger->records);
        $this->expectException(TableNotFoundException::class);
        $this->rows();
    }

    public function test_the_list_is_newest_first_in_pages_of_fifty_with_the_total(): void
    {
        foreach (range(1, 51) as $i) {
            $this->write(AuditLog::SIGN_IN, self::ALICE);
        }
        $this->write(AuditLog::SIGN_OUT, self::ALICE);

        $first = $this->reader()->list(new AuditLogFilters(), 1);
        $second = $this->reader()->list(new AuditLogFilters(), 2);

        self::assertSame(52, $first['totalItems']);
        self::assertCount(AuditLogReader::PER_PAGE, $first['entries']);
        self::assertSame('sign_out', $first['entries'][0]['event']);
        self::assertCount(2, $second['entries']);
    }

    public function test_an_entry_names_its_actor_assistant_and_target(): void
    {
        $this->writer()->write(new AuditLogRecord(AuditLog::ASSISTANT_CONNECTED, actorId: self::ALICE, actorUsername: 'alice', assistantId: 'c0ffee00-0000-4000-8000-000000000001', assistantName: 'Claude', targetIri: '/users/' . self::ALICE, targetType: 'User', clientAddress: '192.0.2.1', userAgent: 'Browser', targetLabel: 'alice', source: AuditLog::SOURCE_ASSISTANT));

        $entry = $this->reader()->list(new AuditLogFilters(), 1)['entries'][0];
        unset($entry['id']);

        self::assertSame([
            'createdAt' => '2026-12-01T12:00:00+00:00',
            'event' => 'assistant_connected',
            'outcome' => 'success',
            'reason' => null,
            'source' => 'assistant',
            'actor' => ['@id' => '/users/' . self::ALICE, 'username' => 'alice'],
            'assistant' => ['id' => 'c0ffee00-0000-4000-8000-000000000001', 'name' => 'Claude'],
            'target' => ['@id' => '/users/' . self::ALICE, 'type' => 'User', 'label' => 'alice'],
            'clientAddress' => '192.0.2.1',
            'userAgent' => 'Browser',
            'attemptFingerprint' => null,
            'impersonatedBy' => null,
        ], $entry);
    }

    public function test_an_entry_recorded_while_impersonating_names_who_is_impersonating(): void
    {
        $this->writer()->write(new AuditLogRecord(AuditLog::USERNAME_CHANGED, actorId: self::ALICE, actorUsername: 'alice', source: AuditLog::SOURCE_USER, impersonatorId: self::BOB, impersonatorUsername: 'bob'));
        $this->writer()->write(new AuditLogRecord(AuditLog::USERNAME_CHANGED, actorId: self::ALICE, actorUsername: 'alice', source: AuditLog::SOURCE_USER, impersonatorUsername: 'console_user'));

        self::assertSame(
            [['@id' => null, 'label' => 'console_user'], ['@id' => '/users/' . self::BOB, 'label' => 'bob']],
            array_column($this->reader()->list(new AuditLogFilters(), 1)['entries'], 'impersonatedBy'),
        );
    }

    public function test_only_the_impersonated_user_acting_names_the_impersonator(): void
    {
        $tokens = new TokenStorage();
        $requests = new RequestStack();
        $requests->push(Request::create('/'));
        $log = new AuditLog($this->writer(), $tokens, $requests, new ClientIpAddressResolver(), $this->createStub(IriConverterInterface::class), bin2hex(random_bytes(16)));
        $admin = new User();
        $admin->setUsername('admin');
        $alice = new User();
        $alice->setUsername('alice');
        $tokens->setToken(new SwitchUserToken($alice, 'main', ['ROLE_USER'], new UsernamePasswordToken($admin, 'main', ['ROLE_SUPER_ADMIN'])));

        $log->record(AuditLog::USERNAME_CHANGED);
        $log->record(AuditLog::IMPERSONATION_ENDED, actor: $admin);

        self::assertSame([
            ['username_changed', 'alice', 'admin', 'user'],
            ['impersonation_ended', 'admin', null, 'user'],
        ], array_map(static fn (array $row): array => [$row['event'], $row['actor_username'], $row['impersonator_username'], $row['source']], $this->rows()));
    }

    public function test_an_entry_with_no_actor_assistant_or_target_has_null_for_each(): void
    {
        $this->writer()->write(new AuditLogRecord(AuditLog::SIGN_IN, AuditLog::FAILURE, attemptFingerprint: str_repeat('f', 64)));

        $entry = $this->reader()->list(new AuditLogFilters(), 1)['entries'][0];

        self::assertNull($entry['actor']);
        self::assertNull($entry['assistant']);
        self::assertNull($entry['target']);
        self::assertSame('anonymous', $entry['source']);
        self::assertSame(str_repeat('f', 64), $entry['attemptFingerprint']);
        self::assertNull($entry['impersonatedBy']);
    }

    public function test_each_filter_narrows_the_list(): void
    {
        $this->write(AuditLog::SIGN_IN, self::ALICE, '/users/' . self::ALICE);
        $this->write(AuditLog::SIGN_IN, self::BOB, '/users/' . self::BOB, AuditLog::FAILURE);
        $this->clock->modify('+2 days');
        $this->write(AuditLog::PASSWORD_CHANGED, self::ALICE, '/users/' . self::BOB);

        $events = fn (AuditLogFilters $filters): array => array_column($this->reader()->list($filters, 1)['entries'], 'event');

        self::assertSame(['password_changed', 'sign_in'], $events(new AuditLogFilters(actorId: self::ALICE)));
        self::assertSame(['sign_in', 'sign_in'], $events(new AuditLogFilters(event: AuditLog::SIGN_IN)));
        self::assertSame(['password_changed', 'sign_in'], $events(new AuditLogFilters(targetIri: '/users/' . self::BOB)));
        self::assertSame(['sign_in'], $events(new AuditLogFilters(outcome: AuditLog::FAILURE)));
        self::assertSame(['password_changed'], $events(new AuditLogFilters(after: new \DateTimeImmutable('2026-12-02 00:00:00'))));
        self::assertSame(['sign_in', 'sign_in'], $events(new AuditLogFilters(before: new \DateTimeImmutable('2026-12-02 00:00:00'))));
        self::assertSame([], $events(new AuditLogFilters(actorId: self::BOB, outcome: AuditLog::SUCCESS)));
    }

    public function test_a_date_filter_is_compared_at_its_own_utc_offset(): void
    {
        $this->write(AuditLog::SIGN_IN, self::ALICE);

        $events = fn (AuditLogFilters $filters): array => array_column($this->reader()->list($filters, 1)['entries'], 'event');

        self::assertSame(['sign_in'], $events(new AuditLogFilters(after: new \DateTimeImmutable('2026-12-01T13:30:00+02:00'))));
        self::assertSame([], $events(new AuditLogFilters(before: new \DateTimeImmutable('2026-12-01T13:30:00+02:00'))));
        self::assertSame([], $events(new AuditLogFilters(after: new \DateTimeImmutable('2026-12-01T07:30:00-05:00'))));
        self::assertSame(['sign_in'], $events(new AuditLogFilters(before: new \DateTimeImmutable('2026-12-01T07:30:00-05:00'))));
    }

    public function test_an_entry_is_stored_and_read_in_utc_whatever_the_clock_zone(): void
    {
        $this->clock = new MockClock('2026-12-01 14:00:00', 'Europe/Paris');

        $this->write(AuditLog::SIGN_IN, self::ALICE);

        self::assertSame('2026-12-01 13:00:00', substr((string) $this->rows()[0]['created_at'], 0, 19));
        self::assertSame('2026-12-01T13:00:00+00:00', $this->reader()->list(new AuditLogFilters(), 1)['entries'][0]['createdAt']);
    }

    public function test_entries_written_at_one_instant_are_paged_without_repeating_or_skipping_one(): void
    {
        [$connection, $table, $columns] = $this->store()->table();
        foreach (range(1, 51) as $i) {
            $this->write(AuditLog::SIGN_IN, self::ALICE);
        }
        $connection->executeStatement(\sprintf('UPDATE %s SET %s = 1', $table, $columns['sequence']));

        $ids = array_merge(...array_map(fn (int $page): array => array_column($this->reader()->list(new AuditLogFilters(), $page)['entries'], 'id'), [1, 2]));

        self::assertCount(51, array_unique($ids));
        self::assertSame($ids, array_column($this->rowsByIdDescending(), 'id'));
    }

    public function test_an_entry_outside_a_transaction_is_a_plain_insert_and_inside_one_a_savepoint(): void
    {
        [$connection] = $this->store()->table();
        $this->statements = [];

        $this->write(AuditLog::SIGN_IN, self::ALICE);

        self::assertSame([], array_values(array_filter($this->statements, static fn (string $statement): bool => 1 === preg_match('/transaction|savepoint|commit/i', $statement))));

        $connection->beginTransaction();
        $this->statements = [];
        $this->write(AuditLog::SIGN_OUT, self::ALICE);
        $connection->commit();

        self::assertNotSame([], array_filter($this->statements, static fn (string $statement): bool => 1 === preg_match('/^SAVEPOINT /i', $statement)));
        self::assertCount(2, $this->rows());
    }

    public function test_entries_are_indexed_for_the_outcome_filter_in_list_order(): void
    {
        $indexes = array_map(static fn (array $index): array => $index['columns'], $this->entityManager->getClassMetadata(AuditLogEntry::class)->table['indexes']);

        self::assertContains(['outcome', 'sequence'], $indexes);
    }

    public function test_the_entries_about_a_user_are_those_they_made_and_those_naming_them(): void
    {
        $this->write(AuditLog::SIGN_IN, self::ALICE, '/users/' . self::ALICE);
        $this->write(AuditLog::USER_ROLES_CHANGED, self::BOB, '/users/' . self::ALICE);
        $this->write(AuditLog::SIGN_IN, self::BOB, '/users/' . self::BOB);

        self::assertSame(['user_roles_changed', 'sign_in'], array_column($this->reader()->aboutUser(self::ALICE, '/users/' . self::ALICE), 'event'));
    }

    public function test_a_user_iri_resolves_to_its_id_and_anything_else_to_null(): void
    {
        self::assertSame(self::ALICE, $this->reader()->userIdFromIri('/users/' . self::ALICE));
        self::assertNull($this->reader()->userIdFromIri('/pages/1'));
    }

    public function test_the_purge_deletes_entries_past_their_age_and_clears_addresses_past_theirs(): void
    {
        $this->write(AuditLog::SIGN_IN, self::ALICE);
        $this->clock->modify('+300 days');
        $this->write(AuditLog::SIGN_OUT, self::ALICE);
        $this->clock->modify('+100 days');

        self::assertSame(['expired' => 1, 'clientAddressesCleared' => 1], $this->purger(365, 90)->purge());
        $rows = $this->rows();
        self::assertSame(['sign_out'], array_column($rows, 'event'));
        self::assertNull($rows[0]['client_address']);
        self::assertSame(['expired' => 0, 'clientAddressesCleared' => 0], $this->purger(365, 90)->purge());
    }

    public function test_an_address_younger_than_its_limit_is_kept(): void
    {
        $this->write(AuditLog::SIGN_IN, self::ALICE);
        $this->clock->modify('+89 days +23 hours');

        self::assertSame(['expired' => 0, 'clientAddressesCleared' => 0], $this->purger(365, 90)->purge());
        self::assertSame('2001:db8::1', $this->rows()[0]['client_address']);
    }

    public function test_limits_out_of_bounds_from_the_environment_fail_the_purge_before_anything_changes(): void
    {
        $this->write(AuditLog::SIGN_IN, self::ALICE);
        $this->clock->modify('+400 days');

        try {
            $this->purger('365', '0')->purge();
            self::fail('The purge ran with no days.');
        } catch (\InvalidArgumentException $exception) {
            self::assertSame('silverback_api_components.audit_log.client_address_max_age_days must be an integer from 1 to 3650; got 0.', $exception->getMessage());
        }
        self::assertCount(1, $this->rows());
    }

    public function test_limits_read_from_the_environment_are_taken_as_integers(): void
    {
        $limits = new AuditLogLimits('400', 30);

        self::assertSame(400, $limits->maxAgeDays);
        self::assertSame(30, $limits->clientAddressMaxAgeDays);
    }

    public function test_the_command_says_what_it_deleted_and_cleared(): void
    {
        $this->write(AuditLog::SIGN_IN, self::ALICE);
        $this->clock->modify('+100 days');
        $tester = new CommandTester(new PurgeAuditLogCommand($this->purger(365, 90)));

        self::assertSame(0, $tester->execute([]));
        self::assertSame('Deleted 0 expired entries and cleared 1 client addresses.' . \PHP_EOL, $tester->getDisplay());
    }

    private function purger(mixed $maxAgeDays, mixed $clientAddressMaxAgeDays): AuditLogPurger
    {
        return new AuditLogPurger($this->store(), $this->clock, $maxAgeDays, $clientAddressMaxAgeDays);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rowsByIdDescending(): array
    {
        [$connection, $table, $columns] = $this->store()->table();

        return $connection->fetchAllAssociative(\sprintf('SELECT %s AS id FROM %s ORDER BY %s DESC', $columns['id'], $table, $columns['id']));
    }
}
