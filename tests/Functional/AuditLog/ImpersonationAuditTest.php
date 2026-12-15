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

use Silverback\ApiComponentsBundle\Factory\AuditLog\AuditLogAlertEmailFactory;
use Silverback\ApiComponentsBundle\Helper\AuditLog\Alert\AuditLogAlerter;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLog;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuditLogTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\User\UserTrait;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;

final class ImpersonationAuditTest extends FunctionalTestCase
{
    use AuditLogTrait;
    use UserTrait;

    public function test_switching_to_an_unknown_username_is_a_403_not_a_500(): void
    {
        $client = static::createClient();
        self::loginWithRoles($client, ['ROLE_SUPER_ADMIN'], 'super_admin', 'super@example.com');

        $client->request('GET', '/me', ['query' => ['_switch_user' => 'nobody_at_all']]);

        self::assertResponseStatusCodeSame(403);
        self::assertSame([], self::auditRows(AuditLog::IMPERSONATION_STARTED));
    }

    public function test_switching_needs_the_role_allowed_to_switch(): void
    {
        $client = static::createClient();
        self::createUserWithRole('bob', self::generatedSecret(), 'ROLE_USER', 'bob@example.com');
        self::loginWithRoles($client, ['ROLE_USER_ADMIN'], 'user_admin', 'useradmin@example.com');

        $client->request('GET', '/me', ['query' => ['_switch_user' => 'bob']]);

        self::assertResponseStatusCodeSame(403);
        self::assertSame([], self::auditRows(AuditLog::IMPERSONATION_STARTED));
    }

    public function test_switching_to_a_user_records_the_admin_acting_as_them(): void
    {
        $client = static::createClient();
        $bob = self::createUserWithRole('bob', self::generatedSecret(), 'ROLE_USER', 'bob@example.com');
        $admin = self::loginWithRoles($client, ['ROLE_SUPER_ADMIN'], 'super_admin', 'super@example.com');

        $client->request('GET', '/me', ['query' => ['_switch_user' => 'bob']]);

        self::assertResponseIsSuccessful();
        self::assertSame('bob', $client->getResponse()->toArray()['username']);
        $row = self::assertOneAuditRow(AuditLog::IMPERSONATION_STARTED);
        self::assertSame([strtolower((string) $admin->getId()), 'super_admin'], [$row['actor_id'], $row['actor_username']]);
        self::assertSame([self::iriOf($bob), 'bob', AuditLog::SOURCE_USER], [$row['target_iri'], $row['target_label'], $row['source']]);
        self::assertSame([null, null], [$row['impersonator_id'], $row['impersonator_username']]);
    }

    public function test_switching_on_every_request_of_one_session_records_one_start(): void
    {
        $client = static::createClient();
        self::createUserWithRole('bob', self::generatedSecret(), 'ROLE_USER', 'bob@example.com');
        self::createUserWithRole('carol', self::generatedSecret(), 'ROLE_USER', 'carol@example.com');
        self::loginWithRoles($client, ['ROLE_SUPER_ADMIN'], 'super_admin', 'super@example.com');

        $client->request('GET', '/me', ['query' => ['_switch_user' => 'bob']]);
        $client->request('GET', '/me', ['query' => ['_switch_user' => 'bob']]);
        $client->request('GET', '/me', ['query' => ['_switch_user' => 'carol']]);
        self::loginWithRoles($client, ['ROLE_SUPER_ADMIN'], 'super_admin_2', 'super2@example.com');
        $client->request('GET', '/me', ['query' => ['_switch_user' => 'bob']]);

        self::assertResponseIsSuccessful();
        self::assertSame(
            [['super_admin', 'bob'], ['super_admin', 'carol'], ['super_admin_2', 'bob']],
            array_map(static fn (array $row): array => [$row['actor_username'], $row['target_label']], self::auditRows(AuditLog::IMPERSONATION_STARTED)),
        );
    }

    public function test_an_entry_recorded_while_impersonating_names_the_admin_as_impersonated_by(): void
    {
        $client = static::createClient();
        $bob = self::createUserWithRole('bob', self::generatedSecret(), 'ROLE_USER', 'bob@example.com');
        $carol = self::createUserWithRole('carol', self::generatedSecret(), 'ROLE_USER_ADMIN', 'carol@example.com');
        $admin = self::loginWithRoles($client, ['ROLE_SUPER_ADMIN'], 'super_admin', 'super@example.com');

        self::requestJsonLd($client, 'PATCH', self::iriOf($bob) . '?_switch_user=carol', ['enabled' => false]);

        self::assertResponseStatusCodeSame(200);
        $row = self::assertOneAuditRow(AuditLog::USER_DISABLED);
        self::assertSame([strtolower((string) $carol->getId()), 'carol', AuditLog::SOURCE_USER], [$row['actor_id'], $row['actor_username'], $row['source']]);
        self::assertSame([strtolower((string) $admin->getId()), 'super_admin'], [$row['impersonator_id'], $row['impersonator_username']]);

        self::loginWithRoles($client, ['ROLE_USER_ADMIN'], 'reader', 'reader@example.com');
        $client->request('GET', '/_/audit_log_entries', ['query' => ['event' => AuditLog::USER_DISABLED]]);
        $entry = $client->getResponse()->toArray()['entries'][0];
        self::assertSame(['@id' => self::iriOf($admin), 'label' => 'super_admin'], $entry['impersonatedBy']);
        self::assertSame(['@id' => self::iriOf($carol), 'username' => 'carol'], $entry['actor']);
    }

    public function test_an_entry_recorded_without_impersonation_has_no_impersonated_by(): void
    {
        $client = static::createClient();
        $bob = self::createUserWithRole('bob', self::generatedSecret(), 'ROLE_USER', 'bob@example.com');
        self::loginWithRoles($client, ['ROLE_SUPER_ADMIN'], 'super_admin', 'super@example.com');

        self::requestJsonLd($client, 'PATCH', self::iriOf($bob), ['username' => 'bobby']);
        self::loginWithRoles($client, ['ROLE_USER_ADMIN'], 'reader', 'reader@example.com');
        $client->request('GET', '/_/audit_log_entries', ['query' => ['event' => AuditLog::USERNAME_CHANGED]]);

        self::assertNull($client->getResponse()->toArray()['entries'][0]['impersonatedBy']);
    }

    public function test_switching_emails_the_user_admins_once_a_window_for_each_admin_and_account(): void
    {
        $client = static::createClient();
        self::createUserWithRole('bob', self::generatedSecret(), 'ROLE_USER', 'bob@example.com');
        self::createUserWithRole('useradmin', self::generatedSecret(), 'ROLE_USER_ADMIN', 'useradmin@example.com');
        self::loginWithRoles($client, ['ROLE_SUPER_ADMIN'], 'super_admin', 'super@example.com');

        $client->request('GET', '/me', ['query' => ['_switch_user' => 'bob']]);
        $first = self::alertEmails();
        $client->request('GET', '/me', ['query' => ['_switch_user' => 'bob']]);

        self::assertSame([], self::alertEmails());
        self::assertCount(1, $first);
        self::assertSame(AuditLogAlerter::IMPERSONATION_STARTED, $first[0]->getContext()['rule']);
        self::assertStringContainsString('super_admin started acting as the account bob.', preg_replace('/\s+/', ' ', strip_tags((string) $first[0]->getHtmlBody())) ?? '');
    }

    /**
     * @return list<TemplatedEmail>
     */
    private static function alertEmails(): array
    {
        return array_values(array_filter(self::sentTemplatedEmails(), static fn (TemplatedEmail $email): bool => str_starts_with((string) $email->getHeaders()->get('X-Message-ID')?->getBodyAsString(), AuditLogAlertEmailFactory::MESSAGE_ID_PREFIX . '-')));
    }
}
