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

use ApiPlatform\Test\Client;
use Monolog\Level;
use Monolog\LogRecord;
use Silverback\ApiComponentsBundle\Factory\AuditLog\AuditLogAlertEmailFactory;
use Silverback\ApiComponentsBundle\Helper\AuditLog\Alert\AuditLogAlerter;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Stub\SwitchableMailer;
use Silverback\ApiComponentsBundle\Tests\Functional\TwoFactor\TwoFactorTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\User\UserTrait;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;

final class AuditLogAlertsTest extends FunctionalTestCase
{
    use TwoFactorTrait;
    use UserTrait;

    public function test_ten_failed_sign_ins_for_one_account_email_the_enabled_user_admins_once(): void
    {
        $client = static::createClient();
        self::createUserAdmins();
        $alice = self::createUserWithRole('alice', self::generatedSecret(), 'ROLE_USER', 'alice@example.com');

        $alerts = [];
        for ($attempt = 1; $attempt <= 11; ++$attempt) {
            self::failSignIn($client, 'alice', '192.0.2.' . $attempt);
            $alerts[$attempt] = self::alertEmails();
        }

        self::assertSame([], array_merge(...array_values(\array_slice($alerts, 0, 9))));
        self::assertSame([], $alerts[11]);
        self::assertCount(1, $alerts[10]);
        $email = $alerts[10][0];
        self::assertSame(['super@example.com', 'useradmin@example.com'], self::recipients($email));
        self::assertSame('Security alert on New Website', $email->getSubject());
        $context = $email->getContext();
        self::assertSame([AuditLogAlerter::FAILED_SIGN_INS, 'target', 10, 15], [$context['rule'], $context['subject_kind'], $context['count'], $context['window_minutes']]);
        self::assertSame(['@id' => self::iriOf($alice), 'type' => 'User', 'label' => 'alice'], $context['entry']['target']);
        self::assertSame('New Website', $context['website_name']);
        $html = self::html($email);
        self::assertStringContainsString('10 failed sign-in attempts for the account alice within 15 minutes', $html);
    }

    public function test_ten_failed_sign_ins_from_one_network_email_the_user_admins_once_whatever_the_usernames(): void
    {
        $client = static::createClient();
        self::createUserAdmins();

        $alerts = [];
        for ($attempt = 1; $attempt <= 11; ++$attempt) {
            self::failSignIn($client, 'nobody' . $attempt, '2001:db8:1:2::' . dechex($attempt));
            array_push($alerts, ...self::alertEmails());
        }

        self::assertCount(1, $alerts);
        $context = $alerts[0]->getContext();
        self::assertSame([AuditLogAlerter::FAILED_SIGN_INS, 'network', '2001:db8:1:2::a'], [$context['rule'], $context['subject_kind'], $context['entry']['clientAddress']]);
        self::assertStringContainsString('10 failed sign-in attempts from the network of 2001:db8:1:2::a within 15 minutes', self::html($alerts[0]));
        self::assertStringNotContainsString('nobody', self::html($alerts[0]));
    }

    public function test_an_account_given_an_admin_role_emails_the_user_admins_once_a_window(): void
    {
        $client = static::createClient();
        self::createUserAdmins();
        $bob = self::createUserWithRole('bob', self::generatedSecret(), 'ROLE_USER', 'bob@example.com');
        self::loginWithRoles($client, ['ROLE_SUPER_ADMIN'], 'granting_admin', 'granting@example.com');

        self::requestJsonLd($client, 'PATCH', self::iriOf($bob), ['roles' => ['ROLE_CMS_ADMIN']]);
        self::assertResponseStatusCodeSame(200);
        $first = self::alertEmails();
        self::requestJsonLd($client, 'PATCH', self::iriOf($bob), ['roles' => ['ROLE_ADMIN']]);
        self::assertResponseStatusCodeSame(200);

        self::assertSame([], self::alertEmails());
        self::assertCount(1, $first);
        self::assertSame(['granting@example.com', 'super@example.com', 'useradmin@example.com'], self::recipients($first[0]));
        $context = $first[0]->getContext();
        self::assertSame([AuditLogAlerter::ADMIN_ROLE_GRANTED, ['ROLE_CMS_ADMIN']], [$context['rule'], $context['roles']]);
        $html = self::html($first[0]);
        self::assertStringContainsString('The account bob was given ROLE_CMS_ADMIN.', $html);
        self::assertStringContainsString('Made by granting_admin.', $html);
    }

    public function test_a_role_reaching_no_new_admin_role_sends_nothing(): void
    {
        $client = static::createClient();
        self::createUserAdmins();
        $bob = self::createUserWithRole('bob', self::generatedSecret(), 'ROLE_CMS_ADMIN', 'bob@example.com');
        self::loginWithRoles($client, ['ROLE_SUPER_ADMIN'], 'granting_admin', 'granting@example.com');

        self::requestJsonLd($client, 'PATCH', self::iriOf($bob), ['roles' => ['ROLE_CMS_ADMIN', 'ROLE_ALLOWED_TO_SWITCH']]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame([], self::alertEmails());
    }

    public function test_an_account_created_with_an_admin_role_emails_the_user_admins(): void
    {
        $client = static::createClient();
        self::createUserAdmins();
        self::loginWithRoles($client, ['ROLE_SUPER_ADMIN'], 'granting_admin', 'granting@example.com');

        self::requestJsonLd($client, 'POST', '/users', ['username' => 'carol', 'emailAddress' => 'carol@example.com', 'plainPassword' => self::generatedSecret(), 'roles' => ['ROLE_USER_ADMIN']]);

        self::assertResponseStatusCodeSame(201);
        $alerts = self::alertEmails();
        self::assertCount(1, $alerts);
        self::assertSame([AuditLogAlerter::ADMIN_ROLE_GRANTED, ['ROLE_USER_ADMIN']], [$alerts[0]->getContext()['rule'], $alerts[0]->getContext()['roles']]);
    }

    public function test_a_two_factor_reset_emails_the_user_admins_with_a_link_to_the_security_log(): void
    {
        self::setEmailLinkDefaultOrigin('https://admin.example.com');
        $client = static::createClient();
        self::createUserAdmins();
        $user = self::createUserWithRole('dave', self::generatedSecret(), 'ROLE_USER', 'dave@example.com');
        self::enableTotp($user);
        self::loginWithRoles($client, ['ROLE_SUPER_ADMIN'], 'admin_user', 'admin@example.com');

        self::postJson($client, '/2fa/reset/' . $user->getId());

        self::assertResponseStatusCodeSame(204);
        $alerts = self::alertEmails();
        self::assertCount(1, $alerts);
        $context = $alerts[0]->getContext();
        self::assertSame([AuditLogAlerter::TWO_FACTOR_RESET, 'https://admin.example.com/_cwa/settings#security'], [$context['rule'], $context['admin_url']]);
        $html = self::html($alerts[0]);
        self::assertStringContainsString('Two-factor sign-in was turned off for the account dave by admin_user.', $html);
        self::assertStringContainsString('https://admin.example.com/_cwa/settings#security', $html);
    }

    public function test_configured_recipients_thresholds_and_switches_replace_the_defaults(): void
    {
        static::bootKernel(['bundleConfig' => ['audit_log' => ['alerts' => [
            'recipients' => '"Security, Team" <security@example.com>',
            'admin_page_path' => '/admin/security',
            'failed_sign_ins' => ['threshold' => 2, 'window_minutes' => 5],
            'two_factor_reset' => ['enabled' => false],
        ]]]]);
        self::setEmailLinkDefaultOrigin('https://admin.example.com');
        $client = static::createClient();
        self::createUserAdmins();
        $user = self::createUserWithRole('dave', self::generatedSecret(), 'ROLE_USER', 'dave@example.com');
        self::enableTotp($user);

        self::failSignIn($client, 'dave', '192.0.2.1');
        self::assertSame([], self::alertEmails());
        self::failSignIn($client, 'dave', '192.0.2.2');
        $alerts = self::alertEmails();
        self::loginWithRoles($client, ['ROLE_SUPER_ADMIN'], 'admin_user', 'admin@example.com');
        self::postJson($client, '/2fa/reset/' . $user->getId());

        self::assertSame([], self::alertEmails());
        self::assertCount(1, $alerts);
        self::assertSame(['security@example.com'], self::recipients($alerts[0]));
        self::assertSame([2, 5, 'https://admin.example.com/admin/security'], [$alerts[0]->getContext()['count'], $alerts[0]->getContext()['window_minutes'], $alerts[0]->getContext()['admin_url']]);
    }

    public function test_a_failed_send_is_logged_and_never_fails_the_request(): void
    {
        $client = static::createClient();
        self::createUserAdmins();
        $user = self::createUserWithRole('dave', self::generatedSecret(), 'ROLE_USER', 'dave@example.com');
        self::enableTotp($user);
        self::loginWithRoles($client, ['ROLE_SUPER_ADMIN'], 'admin_user', 'admin@example.com');
        SwitchableMailer::setUnreachable(true);

        self::postJson($client, '/2fa/reset/' . $user->getId());

        self::assertResponseStatusCodeSame(204);
        self::assertLogged('the failed alert', static fn (LogRecord $record): bool => Level::Error === $record->level && str_contains($record->message, 'The security alert two_factor_reset was not sent'));
    }

    private static function createUserAdmins(): void
    {
        self::createUserWithRole('useradmin', self::generatedSecret(), 'ROLE_USER_ADMIN', 'useradmin@example.com');
        self::createUserWithRole('super', self::generatedSecret(), 'ROLE_SUPER_ADMIN', 'super@example.com');
        self::createUserWithRole('cms', self::generatedSecret(), 'ROLE_CMS_ADMIN', 'cms@example.com');
        $disabled = self::createUserWithRole('disabled_admin', self::generatedSecret(), 'ROLE_USER_ADMIN', 'disabled@example.com');
        self::disableUser($disabled);
    }

    private static function failSignIn(Client $client, string $username, string $address): void
    {
        $client->getKernelBrowser()->setServerParameter('REMOTE_ADDR', $address);
        $client->request('POST', '/login', ['json' => ['username' => $username, 'password' => self::generatedSecret()]]);
        self::assertResponseStatusCodeSame(401);
    }

    /**
     * @return list<TemplatedEmail>
     */
    private static function alertEmails(): array
    {
        return array_values(array_filter(self::sentTemplatedEmails(), static fn (TemplatedEmail $email): bool => str_starts_with((string) $email->getHeaders()->get('X-Message-ID')?->getBodyAsString(), AuditLogAlertEmailFactory::MESSAGE_ID_PREFIX . '-')));
    }

    /**
     * @return list<string>
     */
    private static function recipients(TemplatedEmail $email): array
    {
        $addresses = array_map(static fn ($address): string => $address->getAddress(), $email->getTo());
        sort($addresses);

        return $addresses;
    }

    private static function html(TemplatedEmail $email): string
    {
        return preg_replace('/\s+/', ' ', html_entity_decode(strip_tags((string) $email->getHtmlBody()))) ?? '';
    }
}
