<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Functional\AuditLog;

use Monolog\Level;
use Monolog\LogRecord;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLog;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLogDispatcher;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuditLogTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\User\UserTrait;

final class AuditLogForwardingTest extends FunctionalTestCase
{
    use AuditLogTrait;
    use UserTrait;

    public function test_a_stored_entry_is_forwarded_to_the_cwa_audit_channel_as_the_api_returns_it(): void
    {
        $client = static::createClient();
        self::createUserWithRole('alice', self::generatedSecret(), 'ROLE_USER', 'alice@example.com');

        $client->getKernelBrowser()->setServerParameter('REMOTE_ADDR', '192.0.2.10');
        $client->request('POST', '/login', ['json' => ['username' => 'alice', 'password' => self::generatedSecret()]]);
        self::assertResponseStatusCodeSame(401);
        $forwarded = self::forwarded();

        self::assertCount(1, $forwarded);
        self::assertSame(Level::Warning, $forwarded[0]->level);
        self::assertSame('Audit log: sign_in failure', $forwarded[0]->message);

        self::loginWithRoles($client, ['ROLE_USER_ADMIN']);
        $client->request('GET', '/_/audit_log_entries', ['query' => ['event' => AuditLog::SIGN_IN]]);
        self::assertResponseIsSuccessful();
        self::assertSame($client->getResponse()->toArray()['entries'][0], $forwarded[0]->context);
    }

    public function test_a_successful_entry_is_forwarded_at_info(): void
    {
        $client = static::createClient();
        $secret = self::generatedSecret();
        self::createUserWithRole('alice', $secret, 'ROLE_USER', 'alice@example.com');

        $client->request('POST', '/login', ['json' => ['username' => 'alice', 'password' => $secret]]);

        self::assertResponseStatusCodeSame(204);
        $forwarded = self::forwarded();
        self::assertCount(1, $forwarded);
        self::assertSame([Level::Info, 'Audit log: sign_in success', AuditLog::SIGN_IN], [$forwarded[0]->level, $forwarded[0]->message, $forwarded[0]->context['event']]);
    }

    public function test_an_entry_rolled_back_with_its_transaction_is_never_forwarded(): void
    {
        static::bootKernel();
        $connection = static::getContainer()->get('silverback.api_components.repository.audit_log_entry')->table()[0];
        $auditLog = static::getContainer()->get(AuditLog::class);

        $connection->beginTransaction();
        $auditLog->record(AuditLog::SITE_SETTING_CHANGED);
        $connection->rollBack();
        $auditLog->record(AuditLog::USER_CREATED);
        $connection->beginTransaction();
        $auditLog->record(AuditLog::USER_DELETED);
        $connection->commit();
        static::getContainer()->get(AuditLogDispatcher::class)->dispatch();

        self::assertSame([AuditLog::USER_CREATED, AuditLog::USER_DELETED], array_map(static fn (LogRecord $record): string => $record->context['event'], self::forwarded()));
    }

    public function test_nothing_is_forwarded_until_the_request_has_been_answered(): void
    {
        static::bootKernel();
        static::getContainer()->get(AuditLog::class)->record(AuditLog::USER_CREATED);

        self::assertSame([], self::forwarded());
        static::getContainer()->get(AuditLogDispatcher::class)->dispatch();
        self::assertCount(1, self::forwarded());
        static::getContainer()->get(AuditLogDispatcher::class)->dispatch();
        self::assertCount(1, self::forwarded());
    }

    /**
     * @return list<LogRecord>
     */
    private static function forwarded(): array
    {
        return array_values(array_filter(self::logRecords(), static fn (LogRecord $record): bool => 'cwa_audit' === $record->channel));
    }
}
