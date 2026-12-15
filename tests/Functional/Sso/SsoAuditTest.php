<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Functional\Sso;

use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLog;
use Silverback\ApiComponentsBundle\Security\EventListener\LoginThrottleListener;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuditLogTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuthenticationTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ResourceTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\TwoFactor\TwoFactorTrait;

final class SsoAuditTest extends FunctionalTestCase
{
    use AuditLogTrait;
    use AuthenticationTrait;
    use ResourceTrait;
    use SsoTrait;
    use TwoFactorTrait;

    public function test_a_provider_sign_in_is_a_sign_in_naming_its_provider(): void
    {
        $client = self::ssoClient();
        $user = self::createUser(['ROLE_USER']);
        self::linkIdentity($user, 'google', 'google-subject');

        self::signInWith($client, 'google');

        $row = self::assertOneAuditRow(AuditLog::SIGN_IN);
        self::assertSame(['success', 'sso_google', self::iriOf($user), strtolower((string) $user->getId()), AuditLog::SOURCE_USER], [$row['outcome'], $row['reason'], $row['target_iri'], $row['actor_id'], $row['source']]);
    }

    public function test_a_provider_sign_in_completed_by_a_second_factor_names_its_provider(): void
    {
        $client = self::ssoClient();
        $user = self::createUser(['ROLE_USER']);
        self::linkIdentity($user, 'microsoft', self::TENANT . ':' . self::OBJECT_ID);
        $totp = self::enableTotp($user);
        self::signInWith($client, 'microsoft');
        self::assertSame([], self::auditRows(AuditLog::SIGN_IN));

        self::postJson($client, '/2fa/verify', ['code' => self::totpCode($totp['secret'])]);

        self::assertResponseStatusCodeSame(204);
        $row = self::assertOneAuditRow(AuditLog::SIGN_IN);
        self::assertSame(['success', 'sso_microsoft'], [$row['outcome'], $row['reason']]);
    }

    public function test_a_password_sign_in_after_a_provider_challenge_names_no_provider(): void
    {
        $client = self::ssoClient();
        $user = self::createUser(['ROLE_USER']);
        self::linkIdentity($user, 'google', 'google-subject');
        $totp = self::enableTotp($user);
        self::signInWith($client, 'google');
        self::signIn($client);

        self::postJson($client, '/2fa/verify', ['code' => self::totpCode($totp['secret'])]);

        self::assertResponseStatusCodeSame(204);
        self::assertNull(self::assertOneAuditRow(AuditLog::SIGN_IN)['reason']);
    }

    public function test_a_provider_sign_in_completed_by_enrolling_names_its_provider(): void
    {
        static::bootKernel(['bundleConfig' => ['two_factor' => ['required_roles' => ['ROLE_USER']]]]);
        $client = self::ssoClient();
        self::linkIdentity(self::createUser(['ROLE_USER']), 'google', 'google-subject');
        self::signInWith($client, 'google');
        self::postJson($client, '/2fa/totp');
        self::assertResponseIsSuccessful();
        parse_str((string) parse_url($client->getResponse()->toArray()['otpauthUri'], \PHP_URL_QUERY), $query);

        self::postJson($client, '/2fa/totp/confirm', ['code' => self::totpCode((string) $query['secret'])]);

        self::assertResponseIsSuccessful();
        self::assertSame('sso_google', self::assertOneAuditRow(AuditLog::SIGN_IN)['reason']);
    }

    public function test_a_disabled_account_refused_at_its_provider_sign_in_is_a_failed_sign_in(): void
    {
        $client = self::ssoClient();
        $user = self::createUser(['ROLE_USER']);
        self::linkIdentity($user, 'google', 'google-subject');
        self::updateUser($user, ['enabled' => false]);

        self::signInWith($client, 'google');

        self::assertLandedOnLogin(['sso_error' => 'account_disabled']);
        $row = self::assertOneAuditRow(AuditLog::SIGN_IN);
        self::assertSame(['failure', 'account_disabled', self::iriOf($user), null], [$row['outcome'], $row['reason'], $row['target_iri'], $row['actor_id']]);
    }

    public function test_an_admin_who_must_link_their_account_is_a_failed_sign_in(): void
    {
        $client = self::ssoClient();
        $admin = self::createUser(['ROLE_CMS_ADMIN']);

        self::signInWith($client, 'google', ['hd' => 'example.com']);

        self::assertLandedOnLogin(['sso_error' => 'link_required']);
        $row = self::assertOneAuditRow(AuditLog::SIGN_IN);
        self::assertSame(['failure', 'link_required', self::iriOf($admin)], [$row['outcome'], $row['reason'], $row['target_iri']]);
    }

    public function test_an_unknown_provider_account_records_nothing(): void
    {
        $client = self::ssoClient();

        self::signInWith($client, 'google');

        self::assertLandedOnLogin(['sso_error' => 'unknown_account']);
        self::assertSame([], self::auditRows());
    }

    public function test_linking_and_unlinking_name_the_user_and_the_provider(): void
    {
        $client = self::ssoClient();
        $user = self::createUser(['ROLE_USER']);
        self::signIn($client);
        self::useJwtCookieFromResponse($client);
        self::postJson($client, '/sso/github/link', ['password' => 'password']);
        parse_str((string) parse_url($client->getResponse()->toArray()['authorizationUrl'], \PHP_URL_QUERY), $query);
        self::gitHubAccount();
        self::returnFrom($client, 'github', ['code' => 'provider-code', 'state' => (string) $query['state']]);
        self::linkIdentity($user, 'google', 'google-subject');

        $client->request('POST', self::API . '/sso/identities/github/unlink', ['json' => ['password' => 'password']]);

        self::assertResponseStatusCodeSame(204);
        $linked = self::assertOneAuditRow(AuditLog::SSO_LINKED);
        $unlinked = self::assertOneAuditRow(AuditLog::SSO_UNLINKED);
        foreach ([$linked, $unlinked] as $row) {
            self::assertSame(['success', 'github', self::iriOf($user), strtolower((string) $user->getId()), 'new_user'], [$row['outcome'], $row['reason'], $row['target_iri'], $row['actor_id'], $row['target_label']]);
        }
    }

    public function test_a_first_sign_in_that_links_an_account_records_the_link_then_the_sign_in(): void
    {
        $client = self::ssoClient();
        $user = self::createUser(['ROLE_USER']);

        self::signInWith($client, 'google', ['hd' => 'example.com']);

        self::assertSame([AuditLog::USER_CREATED, AuditLog::SSO_LINKED, AuditLog::SIGN_IN], self::auditEvents());
        $row = self::assertOneAuditRow(AuditLog::SSO_LINKED);
        self::assertSame(['google', self::iriOf($user), strtolower((string) $user->getId())], [$row['reason'], $row['target_iri'], $row['actor_id']]);
    }

    public function test_provider_sign_ins_never_count_towards_the_password_sign_in_limit(): void
    {
        $client = self::ssoClient();
        self::linkIdentity(self::createUser(['ROLE_USER']), 'google', 'google-subject');
        for ($i = 0; $i <= LoginThrottleListener::USER_LIMIT; ++$i) {
            $client->getKernelBrowser()->getCookieJar()->clear();
            self::signInWith($client, 'google');
            self::assertSame(self::FRONT_END . '/', self::location());
        }

        self::signIn($client);

        self::assertResponseStatusCodeSame(204);
    }

    public function test_a_user_out_of_password_attempts_still_signs_in_with_their_provider(): void
    {
        $client = self::ssoClient();
        self::linkIdentity(self::createUser(['ROLE_USER']), 'google', 'google-subject');
        for ($i = 0; $i < LoginThrottleListener::USER_LIMIT; ++$i) {
            self::signIn($client, password: 'wrong');
        }
        self::signIn($client);
        self::assertResponseStatusCodeSame(429);

        self::signInWith($client, 'google');

        self::assertSame(self::FRONT_END . '/', self::location());
    }
}
