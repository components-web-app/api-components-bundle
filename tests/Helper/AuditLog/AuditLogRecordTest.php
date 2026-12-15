<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Helper\AuditLog;

use ApiPlatform\Metadata\Exception\InvalidArgumentException;
use ApiPlatform\Metadata\IriConverterInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Ramsey\Uuid\Uuid;
use Silverback\ApiComponentsBundle\Command\PurgeAuditLogCommand;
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
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

#[CoversClass(AuditLog::class)]
#[CoversClass(AuditLogWriter::class)]
#[CoversClass(AuditLogReader::class)]
#[CoversClass(AuditLogLimits::class)]
#[CoversClass(PurgeAuditLogCommand::class)]
final class AuditLogRecordTest extends TestCase
{
    use AuditLogDatabaseTrait;

    private const string ALICE = '0a5c2f2e-7f39-4a8f-9d36-1d8a2b6e2c11';

    private TokenStorage $tokens;
    private RequestStack $requests;

    protected function setUp(): void
    {
        $this->setUpAuditLogDatabase();
        $this->tokens = new TokenStorage();
        $this->requests = new RequestStack();
    }

    public function test_an_entry_names_the_actor_assistant_and_target_from_the_token(): void
    {
        $user = self::user('alice', self::ALICE);
        $token = new AssistantToken($user, 'assistant', ['ROLE_USER']);
        $token->setAttribute(AssistantToken::CONNECTION, 'c0ffee00-0000-4000-8000-000000000001');
        $token->setAttribute(AssistantToken::CLIENT_NAME, 'Claude');
        $this->tokens->setToken($token);
        $request = Request::create('/');
        $request->headers->set('User-Agent', 'Browser');
        $this->requests->push($request);

        $this->log('/users/' . self::ALICE)->record(AuditLog::PASSWORD_CHANGED, $user);

        self::assertSame([
            'actor_id' => self::ALICE,
            'actor_username' => 'alice',
            'assistant_id' => 'c0ffee00-0000-4000-8000-000000000001',
            'assistant_name' => 'Claude',
            'target_iri' => '/users/' . self::ALICE,
            'target_type' => 'User',
            'user_agent' => 'Browser',
            'source' => 'assistant',
        ], $this->lastRow(['actor_id', 'actor_username', 'assistant_id', 'assistant_name', 'target_iri', 'target_type', 'user_agent', 'source']));
    }

    public function test_an_assistant_attribute_that_is_not_a_string_is_not_recorded(): void
    {
        $token = new AssistantToken(self::user('alice', self::ALICE), 'assistant', ['ROLE_USER']);
        $token->setAttribute(AssistantToken::CONNECTION, 42);
        $this->tokens->setToken($token);

        $this->log()->record(AuditLog::SIGN_OUT);

        self::assertSame(['assistant_id' => null, 'assistant_name' => null], $this->lastRow(['assistant_id', 'assistant_name']));
    }

    public function test_an_actor_assistant_and_target_iri_given_win_over_the_token_and_the_target(): void
    {
        $this->tokens->setToken(new AssistantToken(self::user('bob', null), 'assistant', ['ROLE_USER']));

        $this->log('/users/' . self::ALICE)->record(AuditLog::USER_DELETED, self::user('carol', null), actor: self::user('alice', self::ALICE), targetIri: '/users/given', assistant: ['given-id', 'Given']);

        self::assertSame([
            'actor_id' => self::ALICE,
            'actor_username' => 'alice',
            'assistant_id' => 'given-id',
            'assistant_name' => 'Given',
            'target_iri' => '/users/given',
            'target_label' => 'carol',
        ], $this->lastRow(['actor_id', 'actor_username', 'assistant_id', 'assistant_name', 'target_iri', 'target_label']));
    }

    public function test_a_user_with_no_id_and_no_target_leave_their_ids_and_type_null(): void
    {
        $this->tokens->setToken(new UsernamePasswordToken(self::user('bob', null), 'main', ['ROLE_USER']));
        $request = Request::create('/');
        $request->headers->set('User-Agent', '');
        $this->requests->push($request);

        $this->log('/users/' . self::ALICE)->record(AuditLog::SIGN_OUT);

        self::assertSame([
            'actor_id' => null,
            'actor_username' => 'bob',
            'assistant_id' => null,
            'assistant_name' => null,
            'target_iri' => null,
            'target_type' => null,
            'user_agent' => null,
            'source' => 'user',
        ], $this->lastRow(['actor_id', 'actor_username', 'assistant_id', 'assistant_name', 'target_iri', 'target_type', 'user_agent', 'source']));
    }

    public function test_a_target_that_is_not_a_user_is_typed_by_its_short_class_name(): void
    {
        $this->log('/site_config_parameters/1')->record(AuditLog::SITE_SETTING_CHANGED, new SiteConfigParameter()->setKey('siteTitle'));

        self::assertSame(['target_type' => 'SiteConfigParameter', 'target_iri' => '/site_config_parameters/1'], $this->lastRow(['target_type', 'target_iri']));
    }

    #[DataProvider('resourceIris')]
    public function test_a_resource_iri_is_null_for_a_blank_node_or_a_resource_with_none(?string $iri, ?string $expected): void
    {
        self::assertSame($expected, $this->log($iri)->iri(new \stdClass()));
    }

    public static function resourceIris(): iterable
    {
        yield 'an iri' => ['/users/' . self::ALICE, '/users/' . self::ALICE];
        yield 'a blank node' => ['/.well-known/genid/abc', null];
        yield 'none' => [null, null];
    }

    public function test_a_resource_the_iri_converter_cannot_name_has_no_iri(): void
    {
        $iriConverter = $this->createStub(IriConverterInterface::class);
        $iriConverter->method('getIriFromResource')->willThrowException(new InvalidArgumentException('No route.'));

        self::assertNull(new AuditLog($this->writer(), $this->tokens, $this->requests, new ClientIpAddressResolver(), $iriConverter, bin2hex(random_bytes(16)))->iri(new \stdClass()));
    }

    public function test_a_value_longer_than_its_column_is_cut_to_the_column_in_characters(): void
    {
        $this->writer()->write(new AuditLogRecord(AuditLog::SIGN_IN, targetIri: '/' . str_repeat('é', 600), targetType: str_repeat('t', 150), clientAddress: str_repeat('a', 60), userAgent: str_repeat('é', 300)));

        $row = $this->rows()[0];
        self::assertSame('/' . str_repeat('é', 499), $row['target_iri']);
        self::assertSame(str_repeat('t', 100), $row['target_type']);
        self::assertSame(str_repeat('a', 45), $row['client_address']);
        self::assertSame(str_repeat('é', 255), $row['user_agent']);
    }

    public function test_entries_written_at_one_instant_take_consecutive_sequence_numbers_from_the_clock(): void
    {
        $this->clock = new MockClock('2999-01-01 00:00:00.000005', 'UTC');

        $this->writer()->write(new AuditLogRecord(AuditLog::SIGN_IN));
        $this->writer()->write(new AuditLogRecord(AuditLog::SIGN_OUT));

        $base = (int) new \DateTimeImmutable('2999-01-01 00:00:00.000005', new \DateTimeZone('UTC'))->format('Uu');
        self::assertSame([$base, $base + 1], array_map(static fn (array $row): int => (int) $row['sequence'], $this->rows()));
    }

    public function test_a_failed_write_is_logged_with_its_event_and_reason_and_without_a_logger_is_silent(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<array<string, mixed>> */
            public array $contexts = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->contexts[] = $context;
            }
        };
        [$connection, $table] = $this->writer()->table();
        $connection->executeStatement('DROP TABLE ' . $table);

        new AuditLogWriter($this->registry, $this->clock)->write(new AuditLogRecord(AuditLog::SIGN_OUT));
        new AuditLogWriter($this->registry, $this->clock, $logger)->write(new AuditLogRecord(AuditLog::SIGN_IN));

        self::assertCount(1, $logger->contexts);
        self::assertSame('sign_in', $logger->contexts[0]['event']);
        self::assertStringContainsString($table, $logger->contexts[0]['message']);
        self::assertInstanceOf(\Throwable::class, $logger->contexts[0]['exception']);
    }

    public function test_an_entry_with_an_actor_id_alone_or_a_target_iri_alone_still_has_an_actor_and_a_target(): void
    {
        $this->writer()->write(new AuditLogRecord(AuditLog::SIGN_IN, actorId: self::ALICE, targetIri: '/users/' . self::ALICE));

        $entry = $this->reader()->list(new AuditLogFilters(), 1)['entries'][0];

        self::assertSame(['@id' => '/users/' . self::ALICE, 'username' => null], $entry['actor']);
        self::assertSame(['@id' => '/users/' . self::ALICE, 'type' => null, 'label' => null], $entry['target']);
    }

    public function test_the_entries_about_a_user_match_their_id_in_any_case(): void
    {
        $this->writer()->write(new AuditLogRecord(AuditLog::SIGN_IN, actorId: self::ALICE));

        self::assertSame(['sign_in'], array_column($this->reader()->aboutUser(strtoupper(self::ALICE), '/users/none'), 'event'));
    }

    #[DataProvider('limitsInBounds')]
    public function test_limits_from_one_day_to_ten_years_are_accepted(int $days): void
    {
        $limits = new AuditLogLimits($days, $days);

        self::assertSame([$days, $days], [$limits->maxAgeDays, $limits->clientAddressMaxAgeDays]);
    }

    public static function limitsInBounds(): iterable
    {
        yield 'one day' => [AuditLogLimits::MIN_AGE_DAYS];
        yield 'ten years' => [AuditLogLimits::MAX_AGE_DAYS];
    }

    #[DataProvider('limitsOutOfBounds')]
    public function test_a_limit_that_is_not_a_whole_number_of_days_in_bounds_is_refused(mixed $days, string $got): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('silverback_api_components.audit_log.max_age_days must be an integer from 1 to 3650; got %s.', $got));

        new AuditLogLimits($days, 90);
    }

    public static function limitsOutOfBounds(): iterable
    {
        yield 'no days' => [0, '0'];
        yield 'over ten years' => [3651, '3651'];
        yield 'a float' => [30.0, '30.0'];
    }

    public function test_the_purge_command_describes_what_it_deletes(): void
    {
        $command = new PurgeAuditLogCommand(new AuditLogPurger($this->writer(), $this->clock, 365, 90));

        self::assertSame('Deletes audit log entries older than audit_log.max_age_days and clears client addresses older than audit_log.client_address_max_age_days.', $command->getDescription());
    }

    private function log(?string $iri = null): AuditLog
    {
        $iriConverter = $this->createStub(IriConverterInterface::class);
        $iriConverter->method('getIriFromResource')->willReturn($iri);

        return new AuditLog($this->writer(), $this->tokens, $this->requests, new ClientIpAddressResolver(), $iriConverter, bin2hex(random_bytes(16)));
    }

    private static function user(string $username, ?string $id): User
    {
        $user = new User();
        $user->setUsername($username);
        if (null !== $id) {
            new \ReflectionProperty(User::class, 'id')->setValue($user, Uuid::fromString(strtoupper($id)));
        }

        return $user;
    }

    /**
     * @param list<string> $columns
     *
     * @return array<string, mixed>
     */
    private function lastRow(array $columns): array
    {
        $rows = $this->rows();
        $row = end($rows);

        return array_combine($columns, array_map(static fn (string $column): mixed => $row[$column], $columns));
    }
}
