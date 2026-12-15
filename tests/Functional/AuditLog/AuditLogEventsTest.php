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
use Monolog\LogRecord;
use Silverback\ApiComponentsBundle\Entity\Core\SiteConfigParameter;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLog;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\FailedCodeLimiter;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TotpAuthenticator;
use Silverback\ApiComponentsBundle\Security\EventListener\SignInAuditListener;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Doctrine\RejectedDeleteMiddleware;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuditLogTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ConsoleTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\LogRecordsTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\TwoFactor\TwoFactorTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\User\UserTrait;

final class AuditLogEventsTest extends FunctionalTestCase
{
    use AuditLogTrait;
    use ConsoleTrait;
    use LogRecordsTrait;
    use TwoFactorTrait;
    use UserTrait;

    private const string ADDRESS = '2001:db8:1:2::7';

    public function test_a_sign_in_names_the_user_their_address_and_browser(): void
    {
        $client = static::createClient();
        $secret = self::generatedSecret();
        $user = self::createUserWithRole('alice', $secret, 'ROLE_USER', 'alice@example.com');

        self::passwordSignIn($client, 'alice', $secret);

        self::assertResponseStatusCodeSame(204);
        $row = self::assertOneAuditRow(AuditLog::SIGN_IN);
        self::assertSame('success', $row['outcome']);
        self::assertSame(strtolower((string) $user->getId()), $row['actor_id']);
        self::assertSame('alice', $row['actor_username']);
        self::assertSame(self::iriOf($user), $row['target_iri']);
        self::assertSame('User', $row['target_type']);
        self::assertSame(self::ADDRESS, $row['client_address']);
        self::assertSame('Audit browser', $row['user_agent']);
        self::assertNull($row['attempt_fingerprint']);
        self::assertSame(['alice', AuditLog::SOURCE_USER], [$row['target_label'], $row['source']]);
    }

    public function test_a_wrong_password_for_a_known_user_names_the_user_as_its_target(): void
    {
        $client = static::createClient();
        $secret = self::generatedSecret();
        $user = self::createUserWithRole('alice', $secret, 'ROLE_USER', 'alice@example.com');

        self::passwordSignIn($client, 'alice', strrev($secret));

        self::assertResponseStatusCodeSame(401);
        $row = self::assertOneAuditRow(AuditLog::SIGN_IN);
        self::assertSame('failure', $row['outcome']);
        self::assertSame('invalid_credentials', $row['reason']);
        self::assertNull($row['actor_id']);
        self::assertSame(self::iriOf($user), $row['target_iri']);
        self::assertNull($row['attempt_fingerprint']);
        self::assertSame(['alice', AuditLog::SOURCE_ANONYMOUS], [$row['target_label'], $row['source']]);
    }

    public function test_an_unknown_username_is_kept_only_as_a_fingerprint_that_matches_however_it_was_typed(): void
    {
        $client = static::createClient();

        self::passwordSignIn($client, 'Ghost.User', self::generatedSecret());
        self::passwordSignIn($client, ' ghost.user ', self::generatedSecret());

        $rows = self::auditRows(AuditLog::SIGN_IN);
        self::assertCount(2, $rows);
        self::assertSame('failure', $rows[0]['outcome']);
        self::assertNull($rows[0]['target_iri']);
        self::assertNull($rows[0]['actor_username']);
        self::assertSame([null, AuditLog::SOURCE_ANONYMOUS], [$rows[0]['target_label'], $rows[0]['source']]);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', (string) $rows[0]['attempt_fingerprint']);
        self::assertSame($rows[0]['attempt_fingerprint'], $rows[1]['attempt_fingerprint']);
        self::assertStringNotContainsStringIgnoringCase('ghost', (string) json_encode($rows));
    }

    public function test_a_disabled_user_signing_in_is_a_failure_for_their_account_status(): void
    {
        $client = static::createClient();
        $secret = self::generatedSecret();
        $user = self::createUserWithRole('alice', $secret, 'ROLE_USER', 'alice@example.com');
        self::disableUser($user);
        self::deleteAuditRows();

        self::passwordSignIn($client, 'alice', $secret);

        self::assertSame('account_status', self::assertOneAuditRow(AuditLog::SIGN_IN)['reason']);
    }

    public function test_a_sign_out_is_recorded_for_the_signed_in_user(): void
    {
        $client = static::createClient();
        $user = self::loginWithRoles($client, ['ROLE_USER']);

        $client->request('POST', '/logout');

        $row = self::assertOneAuditRow(AuditLog::SIGN_OUT);
        self::assertSame(strtolower((string) $user->getId()), $row['actor_id']);
    }

    public function test_a_password_change_names_who_changed_it(): void
    {
        $client = static::createClient();
        $password = self::generatedSecret();
        $user = self::loginAsUserWithPassword($client, $password);

        self::requestJsonLd($client, 'PATCH', self::iriOf($user), ['oldPassword' => $password, 'plainPassword' => self::generatedSecret()]);

        self::assertResponseStatusCodeSame(200);
        $row = self::assertOneAuditRow(AuditLog::PASSWORD_CHANGED);
        self::assertSame(strtolower((string) $user->getId()), $row['actor_id']);
        self::assertSame(self::iriOf($user), $row['target_iri']);
    }

    public function test_a_password_reset_request_and_its_completion_are_recorded(): void
    {
        $client = static::createClient();
        $user = self::createUserWithRole('username', self::generatedSecret(), 'ROLE_USER');

        self::requestJsonLd($client, 'POST', '/password/reset/request/username', null, ['referer' => 'http://www.website.com']);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(self::iriOf($user), self::assertOneAuditRow(AuditLog::PASSWORD_RESET_REQUESTED)['target_iri']);

        $token = self::generatedSecret();
        self::givePasswordResetToken($user, $token, 'now');
        $password = self::generatedSecret();
        self::requestJsonLd($client, 'POST', '/component/forms/password_reset/submit', ['password_update' => ['username' => 'username', 'plainNewPasswordConfirmationToken' => $token, 'plainPassword' => ['first' => $password, 'second' => $password]]], ['referer' => 'http://www.website.com']);

        self::assertResponseStatusCodeSame(201);
        $row = self::assertOneAuditRow(AuditLog::PASSWORD_RESET_COMPLETED);
        self::assertNull($row['actor_id']);
        self::assertSame(self::iriOf($user), $row['target_iri']);
        self::assertSame([], self::auditRows(AuditLog::PASSWORD_CHANGED));
    }

    public function test_an_email_address_change_is_recorded_when_requested_and_when_confirmed(): void
    {
        $client = static::createClient();
        $user = self::createUserWithRole('username', self::generatedSecret(), 'ROLE_USER', 'old@example.com');
        self::giveNewEmailAddress($user, 'new@example.com', 'token');

        self::assertSame(self::iriOf($user), self::assertOneAuditRow(AuditLog::EMAIL_ADDRESS_CHANGE_REQUESTED)['target_iri']);

        $client->request('GET', '/confirm-email/username/new@example.com/token');

        self::assertSame(self::iriOf($user), self::assertOneAuditRow(AuditLog::EMAIL_ADDRESS_CHANGED)['target_iri']);
    }

    public function test_a_user_admin_creating_changing_and_deleting_a_user_is_recorded_against_that_user(): void
    {
        $client = static::createClient();
        $admin = self::loginWithRoles($client, ['ROLE_SUPER_ADMIN']);

        $iri = self::requestJsonLd($client, 'POST', '/users', ['username' => 'created_user', 'emailAddress' => 'created@example.com', 'plainPassword' => self::generatedSecret()])->toArray()['@id'];
        self::requestJsonLd($client, 'PATCH', $iri, ['roles' => ['ROLE_CMS_ADMIN']]);
        self::requestJsonLd($client, 'PATCH', $iri, ['enabled' => false]);
        self::requestJsonLd($client, 'PATCH', $iri, ['enabled' => true]);
        self::requestJsonLd($client, 'DELETE', $iri);

        self::assertResponseStatusCodeSame(204);
        $rows = array_values(array_filter(self::auditRows(), static fn (array $row): bool => $iri === $row['target_iri']));
        self::assertSame(['user_created', 'user_roles_changed', 'user_disabled', 'user_enabled', 'user_deleted'], array_column($rows, 'event'));
        self::assertSame([strtolower((string) $admin->getId())], array_values(array_unique(array_column($rows, 'actor_id'))));
    }

    public function test_a_write_refused_as_the_last_super_admin_records_nothing(): void
    {
        $client = static::createClient();
        $admin = self::loginWithRoles($client, ['ROLE_SUPER_ADMIN']);
        self::deleteAuditRows();

        self::requestJsonLd($client, 'PATCH', self::iriOf($admin), ['enabled' => false]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame([], self::auditRows(AuditLog::USER_DISABLED));
    }

    public function test_two_factor_turned_on_off_and_reset_by_an_admin_are_told_apart(): void
    {
        $client = static::createClient();
        $user = self::createUserWithRole('new_user', 'password', 'ROLE_USER', 'user@example.com');
        self::enableTotp($user);
        self::assertSame(self::iriOf($user), self::assertOneAuditRow(AuditLog::TWO_FACTOR_ENABLED)['target_iri']);

        self::loginWithRoles($client, ['ROLE_SUPER_ADMIN'], 'admin_user', 'admin@example.com');
        self::postJson($client, '/2fa/reset/' . $user->getId());

        self::assertResponseStatusCodeSame(204);
        self::assertSame(self::iriOf($user), self::assertOneAuditRow(AuditLog::TWO_FACTOR_RESET)['target_iri']);
        self::assertSame([], self::auditRows(AuditLog::TWO_FACTOR_DISABLED));
        self::assertSame([], self::auditRows(AuditLog::STEP_UP));
    }

    public function test_the_wrong_code_that_locks_two_factor_sign_in_is_recorded_once(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_USER'], 'blocked_user', 'blocked@example.com');
        self::enableTotp($user);
        self::spendAttempts(FailedCodeLimiter::DAY_KEY_PREFIX . $user->getId(), 19, FailedCodeLimiter::DAY_WINDOW_SECONDS);
        self::signIn($client, 'blocked_user');

        self::postJson($client, '/2fa/verify', ['code' => 'WRONGCODE0']);
        self::postJson($client, '/2fa/verify', ['code' => 'WRONGCODE0']);

        $row = self::assertOneAuditRow(AuditLog::TWO_FACTOR_LOCKED);
        self::assertSame('failure', $row['outcome']);
        self::assertSame('two_factor_locked', $row['reason']);
        self::assertSame(self::iriOf($user), $row['target_iri']);
    }

    public function test_a_site_setting_written_through_the_api_names_the_admin(): void
    {
        $client = static::createClient();
        $admin = self::loginWithRoles($client, ['ROLE_SUPER_ADMIN']);

        self::requestJsonLd($client, 'POST', '/_/site_config_parameters', ['key' => 'siteTitle', 'value' => 'Hello']);

        self::assertResponseStatusCodeSame(201);
        $row = self::assertOneAuditRow(AuditLog::SITE_SETTING_CHANGED);
        self::assertSame(strtolower((string) $admin->getId()), $row['actor_id']);
        self::assertSame('SiteConfigParameter', $row['target_type']);
        self::assertSame('/_/site_config_parameters/siteTitle', $row['target_iri']);
        self::assertSame(['siteTitle', AuditLog::SOURCE_USER], [$row['target_label'], $row['source']]);
        self::assertSame(1, self::countEntities(SiteConfigParameter::class));
    }

    public function test_a_console_write_has_no_actor_and_no_address(): void
    {
        static::bootKernel();

        self::runConsoleCommand('silverback:api-components:user:create', ['username' => 'console_user', 'email' => 'console@example.com', 'password' => self::generatedSecret()]);

        $row = self::assertOneAuditRow(AuditLog::USER_CREATED);
        self::assertNull($row['actor_id']);
        self::assertNull($row['client_address']);
        self::assertNull($row['user_agent']);
        self::assertSame(['console_user', AuditLog::SOURCE_CONSOLE], [$row['target_label'], $row['source']]);
    }

    public function test_no_entry_holds_a_password_token_or_code(): void
    {
        $client = static::createClient();
        $password = self::generatedSecret();
        $newPassword = self::generatedSecret();
        $user = self::createUserWithRole('alice', $password, 'ROLE_USER', 'alice@example.com');
        self::passwordSignIn($client, 'alice', strrev($password));
        self::passwordSignIn($client, 'alice', $password);
        self::requestJsonLd($client, 'PATCH', self::iriOf($user), ['oldPassword' => $password, 'plainPassword' => $newPassword]);
        $stored = self::findUserByUsername('alice');

        $log = (string) json_encode(self::auditRows());
        foreach ([$password, $newPassword, strrev($password), $stored?->getPassword()] as $secret) {
            self::assertStringNotContainsString((string) $secret, $log);
        }
        self::assertGreaterThanOrEqual(3, \count(self::auditRows()));
    }

    public function test_a_failed_audit_write_is_logged_and_the_request_still_succeeds(): void
    {
        $client = static::createClient();
        $secret = self::generatedSecret();
        self::createUserWithRole('alice', $secret, 'ROLE_USER', 'alice@example.com');
        RejectedDeleteMiddleware::setRejectInsertsInto('_acb_audit_log_entry');

        self::passwordSignIn($client, 'alice', $secret);

        self::assertResponseStatusCodeSame(204);
        self::assertLogged('a failed audit write', static fn (LogRecord $record): bool => 'ERROR' === $record->level->getName() && str_starts_with($record->message, 'The audit log entry {event} could not be written'));
        RejectedDeleteMiddleware::setRejectInsertsInto(null);
        self::assertSame([], self::auditRows(AuditLog::SIGN_IN));
    }

    public function test_turning_two_factor_on_and_off_while_signed_in_issues_cookies_but_is_not_a_sign_in(): void
    {
        $client = static::createClient();
        self::createUser(['ROLE_USER']);
        self::signIn($client);
        self::postJson($client, '/2fa/totp', ['password' => 'password']);
        parse_str((string) parse_url($client->getResponse()->toArray()['otpauthUri'], \PHP_URL_QUERY), $query);
        $secret = (string) $query['secret'];

        self::postJson($client, '/2fa/totp/confirm', ['code' => TotpAuthenticator::codeAt($secret, time())]);
        self::assertResponseIsSuccessful();
        self::postJson($client, '/2fa/disable', ['password' => 'password', 'code' => self::totpCode($secret, 1)]);
        self::assertResponseStatusCodeSame(204);

        self::assertOneAuditRow(AuditLog::SIGN_IN);
    }

    public function test_confirming_a_required_enrolment_is_the_sign_in(): void
    {
        static::bootKernel(['bundleConfig' => ['two_factor' => ['required_roles' => ['ROLE_CMS_ADMIN']]]]);
        $client = static::createClient();
        $user = self::createUser(['ROLE_ADMIN']);
        self::signIn($client);
        self::assertResponseStatusCodeSame(403);
        self::assertSame([], self::auditRows(AuditLog::SIGN_IN));
        self::postJson($client, '/2fa/totp');
        parse_str((string) parse_url($client->getResponse()->toArray()['otpauthUri'], \PHP_URL_QUERY), $query);

        self::postJson($client, '/2fa/totp/confirm', ['code' => TotpAuthenticator::codeAt((string) $query['secret'], time())]);

        self::assertResponseIsSuccessful();
        $row = self::assertOneAuditRow(AuditLog::SIGN_IN);
        self::assertSame([AuditLog::SUCCESS, self::iriOf($user)], [$row['outcome'], $row['target_iri']]);
    }

    public function test_a_wrong_sign_in_code_is_a_failed_sign_in_and_a_wrong_step_up_code_a_failed_step_up(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_USER']);
        $secret = self::enableTotp($user)['secret'];
        self::signIn($client);

        self::postJson($client, '/2fa/verify', ['code' => 'WRONGCODE0']);
        self::postJson($client, '/2fa/verify', ['code' => '000000']);
        $rows = self::auditRows(AuditLog::SIGN_IN);
        self::assertSame([[AuditLog::FAILURE, SignInAuditListener::INVALID_CODE, self::iriOf($user), null], [AuditLog::FAILURE, SignInAuditListener::INVALID_CODE, self::iriOf($user), null]], array_map(static fn (array $row): array => [$row['outcome'], $row['reason'], $row['target_iri'], $row['actor_id']], $rows));

        self::signInWithCode($client, $secret);
        self::deleteAuditRows();
        self::postJson($client, '/2fa/disable', ['password' => 'password', 'code' => 'WRONGCODE0']);

        self::assertResponseStatusCodeSame(422);
        self::assertSame([], self::auditRows(AuditLog::SIGN_IN));
        $row = self::assertOneAuditRow(AuditLog::STEP_UP);
        self::assertSame([AuditLog::FAILURE, SignInAuditListener::INVALID_CODE, strtolower((string) $user->getId()), AuditLog::SOURCE_USER], [$row['outcome'], $row['reason'], $row['actor_id'], $row['source']]);
    }

    public function test_a_right_step_up_code_is_not_recorded(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_USER']);
        $secret = self::enableTotp($user)['secret'];
        self::signInWithCode($client, $secret);
        self::deleteAuditRows();

        self::postJson($client, '/2fa/disable', ['password' => 'password', 'code' => self::totpCode($secret, 1)]);

        self::assertResponseIsSuccessful();
        self::assertSame([], self::auditRows(AuditLog::STEP_UP));
        self::assertSame([], self::auditRows(AuditLog::SIGN_IN));
    }

    public function test_a_username_change_is_recorded_against_the_user(): void
    {
        $client = static::createClient();
        $admin = self::loginWithRoles($client, ['ROLE_SUPER_ADMIN']);
        $user = self::createUserWithRole('before_name', self::generatedSecret(), 'ROLE_USER', 'renamed@example.com');

        self::requestJsonLd($client, 'PATCH', self::iriOf($user), ['username' => 'after_name']);

        self::assertResponseStatusCodeSame(200);
        $row = self::assertOneAuditRow(AuditLog::USERNAME_CHANGED);
        self::assertSame([self::iriOf($user), strtolower((string) $admin->getId())], [$row['target_iri'], $row['actor_id']]);
    }

    private static function passwordSignIn(Client $client, string $username, string $password): void
    {
        $client->getKernelBrowser()->setServerParameter('REMOTE_ADDR', self::ADDRESS);
        $client->request('POST', '/login', ['json' => ['username' => $username, 'password' => $password], 'headers' => ['User-Agent' => 'Audit browser']]);
    }
}
