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

use PHPUnit\Framework\Attributes\DataProvider;
use Silverback\ApiComponentsBundle\Entity\Sso\SsoIdentity;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorCookies;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorProof;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuthenticationTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\CookieTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\EmailTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\TwoFactor\TwoFactorDefaultRequiredRolesTest;
use Silverback\ApiComponentsBundle\Tests\Functional\TwoFactor\TwoFactorTrait;
use Symfony\Component\BrowserKit\Cookie;

final class SsoSignInTest extends FunctionalTestCase
{
    use AuthenticationTrait;
    use CookieTrait;
    use EmailTrait;
    use SsoTrait;
    use TwoFactorTrait;

    public function test_a_linked_account_signs_in_and_lands_on_the_redirect_path(): void
    {
        $client = self::ssoClient();
        self::linkIdentity(self::createUser(['ROLE_USER']), 'google', 'google-subject');

        self::signInWith($client, 'google', [], '/admin/pages?tab=2');

        self::assertSame(self::FRONT_END . '/admin/pages?tab=2', self::location());
        self::assertSame('no-store, private', $client->getResponse()->getHeaders(false)['cache-control'][0]);
        self::assertSame('no-referrer', $client->getResponse()->getHeaders(false)['referrer-policy'][0]);
        self::responseCookie('api_components');
        self::assertSame(1, self::responseCookie('cwa_sso_state')->getExpiresTime());
        self::useJwtCookieFromResponse($client);
        $client->request('GET', self::API . '/me');
        self::assertResponseIsSuccessful();
        self::assertSame('new_user', $client->getResponse()->toArray()['username']);
    }

    public function test_a_sign_in_records_when_the_account_was_last_used_and_its_provider_email(): void
    {
        $client = self::ssoClient();
        $user = self::createUser(['ROLE_USER']);
        self::linkIdentity($user, 'google', 'google-subject', 'old@example.com');

        self::signInWith($client, 'google', ['email' => 'new@example.com']);

        $identity = self::identities($user)[0];
        self::assertSame('new@example.com', $identity->emailAddress);
        self::assertEqualsWithDelta(time(), $identity->lastUsedAt?->getTimestamp(), 5);
    }

    public function test_no_provider_token_is_stored(): void
    {
        $client = self::ssoClient();
        self::linkIdentity(self::createUser(['ROLE_USER']), 'google', 'google-subject');

        self::signInWith($client, 'google');

        $connection = static::getEntityManager()->getConnection();
        $dump = json_encode([
            $connection->fetchAllAssociative('SELECT * FROM _acb_sso_identity'),
            $connection->fetchAllAssociative('SELECT * FROM _acb_sso_authorization_request'),
        ]);
        self::assertStringNotContainsString('stub-google-access-token', (string) $dump);
        self::assertStringNotContainsString('stub-provider-refresh-token', (string) $dump);
        self::assertStringNotContainsString('eyJ', (string) $dump);
        self::assertSame([], $connection->fetchAllAssociative('SELECT * FROM _acb_sso_authorization_request'));
    }

    public function test_an_unknown_account_is_never_created(): void
    {
        $client = self::ssoClient();

        self::signInWith($client, 'google', ['email' => 'nobody@example.com']);

        self::assertLandedOnLogin(['sso_error' => 'unknown_account']);
        self::assertResponseHasNoCookie('api_components');
        self::assertSame(0, static::getEntityManager()->getRepository(User::class)->count([]));
        self::assertSame(0, static::getEntityManager()->getRepository(SsoIdentity::class)->count([]));
    }

    public function test_a_verified_email_in_an_allowed_domain_links_an_existing_user(): void
    {
        $client = self::ssoClient();
        $user = self::createUser(['ROLE_USER']);

        self::signInWith($client, 'google', ['hd' => 'example.com']);

        self::assertSame(self::FRONT_END . '/', self::location());
        self::responseCookie('api_components');
        $identities = self::identities($user);
        self::assertCount(1, $identities);
        self::assertSame('google', $identities[0]->provider);
        self::assertSame('google-subject', $identities[0]->subject);
        $email = self::assertOneTemplatedEmailSentTo('user@example.com');
        self::assertSame('An account was linked to your sign-in', $email->getSubject());
        self::assertSame('Google', $email->getContext()['provider_name']);
        self::assertSame('u***@example.com', $email->getContext()['masked_provider_email']);
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function noAutoLink(): iterable
    {
        yield 'google without a hosted domain' => ['google', []];
        yield 'google with another hosted domain' => ['google', ['hd' => 'example.org']];
        yield 'google with an unverified email' => ['google', ['hd' => 'example.com', 'email_verified' => false]];
        yield 'google in a domain that is not allowed' => ['google', ['hd' => 'example.org', 'email' => 'user@example.org']];
        yield 'microsoft in a tenant that is not listed' => ['microsoft', ['tid' => self::OTHER_TENANT, 'iss' => 'https://login.microsoftonline.com/' . self::OTHER_TENANT . '/v2.0']];
    }

    /**
     * @param array<string, mixed> $claims
     */
    #[DataProvider('noAutoLink')]
    public function test_an_email_the_provider_does_not_vouch_for_never_links(string $provider, array $claims): void
    {
        $client = self::ssoClient();
        $user = self::createUser(['ROLE_USER']);
        self::createUser(['ROLE_USER'], 'other_user', 'user@example.org');

        self::signInWith($client, $provider, $claims);

        self::assertResponseStatusCodeSame(302);
        self::assertStringContainsString('sso_error=', self::location());
        self::assertResponseHasNoCookie('api_components');
        self::assertSame([], self::identities($user));
        self::assertNoEmailSent();
    }

    public function test_github_never_links_a_first_sign_in_because_its_verified_email_can_be_stale(): void
    {
        $client = self::ssoClient();
        $user = self::createUser(['ROLE_USER']);
        self::gitHubAccount(583231, 'user@example.com');

        self::signInWith($client, 'github');

        self::assertLandedOnLogin(['sso_error' => 'unknown_account']);
        self::assertSame([], self::identities($user));
    }

    public function test_a_user_whose_stored_email_is_not_verified_is_never_linked(): void
    {
        $client = self::ssoClient();
        $user = self::createUser(['ROLE_USER']);
        self::updateUser($user, ['emailAddressVerified' => false]);

        self::signInWith($client, 'google', ['hd' => 'example.com']);

        self::assertLandedOnLogin(['sso_error' => 'unknown_account']);
        self::assertSame([], self::identities($user));
    }

    public function test_without_allowed_domains_nothing_links(): void
    {
        static::bootKernel(['bundleConfig' => ['sso' => ['google' => ['allowed_domains' => []]]]]);
        $client = self::ssoClient();
        $user = self::createUser(['ROLE_USER']);

        self::signInWith($client, 'google', ['hd' => 'example.com']);

        self::assertLandedOnLogin(['sso_error' => 'unknown_account']);
        self::assertSame([], self::identities($user));
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function adminRoles(): iterable
    {
        yield 'a CMS admin' => [['ROLE_CMS_ADMIN']];
        yield 'a user admin' => [['ROLE_USER_ADMIN']];
        yield 'an admin' => [['ROLE_ADMIN']];
        yield 'a super admin' => [['ROLE_SUPER_ADMIN']];
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('adminRoles')]
    public function test_an_admin_is_never_linked_by_email(array $roles): void
    {
        $client = self::ssoClient();
        $user = self::createUser($roles);

        self::signInWith($client, 'google', ['hd' => 'example.com']);

        self::assertLandedOnLogin(['sso_error' => 'link_required']);
        self::assertResponseHasNoCookie('api_components');
        self::assertSame([], self::identities($user));
    }

    public function test_an_admin_with_a_linked_account_signs_in(): void
    {
        $client = self::ssoClient();
        self::linkIdentity(self::createUser(['ROLE_SUPER_ADMIN']), 'google', 'google-subject');

        self::signInWith($client, 'google');

        self::assertSame(self::FRONT_END . '/', self::location());
        self::responseCookie('api_components');
    }

    public function test_a_disabled_user_does_not_sign_in(): void
    {
        $client = self::ssoClient();
        $user = self::createUser(['ROLE_USER']);
        self::linkIdentity($user, 'google', 'google-subject');
        self::updateUser($user, ['enabled' => false]);

        self::signInWith($client, 'google');

        self::assertLandedOnLogin(['sso_error' => 'account_disabled']);
        self::assertResponseHasNoCookie('api_components');
    }

    public function test_a_verified_provider_email_verifies_the_same_stored_email(): void
    {
        $client = self::ssoClient();
        $user = self::createUser(['ROLE_USER']);
        self::linkIdentity($user, 'google', 'google-subject');
        self::updateUser($user, ['emailAddressVerified' => false]);

        self::signInWith($client, 'google', ['hd' => 'example.com']);

        self::assertSame(self::FRONT_END . '/', self::location());
        self::assertTrue(self::reloadUser($user)->isEmailAddressVerified());
    }

    public function test_an_unverified_user_whose_provider_does_not_vouch_for_the_email_is_refused(): void
    {
        $client = self::ssoClient();
        $user = self::createUser(['ROLE_USER']);
        self::linkIdentity($user, 'google', 'google-subject');
        self::updateUser($user, ['emailAddressVerified' => false]);

        self::signInWith($client, 'google', ['email_verified' => false]);

        self::assertLandedOnLogin(['sso_error' => 'email_not_verified']);
        self::assertResponseHasNoCookie('api_components');
    }

    public function test_a_user_with_two_factor_is_challenged_after_the_provider(): void
    {
        $client = self::ssoClient();
        $user = self::createUser(['ROLE_USER']);
        self::linkIdentity($user, 'google', 'google-subject');
        $totp = self::enableTotp($user);

        self::signInWith($client, 'google', [], '/admin');

        self::assertLandedOnLogin(['two_factor' => '1', 'two_factor_methods' => 'totp,recovery', 'trusted_device_days' => '30', 'redirect' => '/admin']);
        self::assertResponseHasNoCookie('api_components');
        self::responseCookie(TwoFactorCookies::CHALLENGE);
        self::postJson($client, '/2fa/verify', ['code' => self::totpCode($totp['secret'])]);
        self::assertResponseStatusCodeSame(204);
        self::responseCookie('api_components');
    }

    public function test_a_trusted_device_skips_the_challenge_after_the_provider(): void
    {
        $client = self::ssoClient();
        $user = self::createUser(['ROLE_USER']);
        self::linkIdentity($user, 'google', 'google-subject');
        $totp = self::enableTotp($user);
        self::signIn($client);
        self::postJson($client, '/2fa/verify', ['code' => self::totpCode($totp['secret']), 'trustDevice' => true]);
        self::assertResponseStatusCodeSame(204);
        $trusted = self::responseCookie(TwoFactorCookies::TRUSTED_DEVICE);
        self::assertSame('/login', $trusted->getPath());
        $client->getKernelBrowser()->getCookieJar()->clear();
        $client->getKernelBrowser()->getCookieJar()->set(new Cookie(TwoFactorCookies::TRUSTED_DEVICE, $trusted->getValue(), null, '/sso/', 'example.com', true));

        self::signInWith($client, 'google');

        self::assertSame(self::FRONT_END . '/', self::location());
        $payload = json_decode((string) base64_decode(strtr(explode('.', (string) self::responseCookie('api_components')->getValue())[1], '-_', '+/'), true), true);
        self::assertTrue($payload[TwoFactorProof::CLAIM] ?? null);
    }

    public function test_an_admin_without_two_factor_signing_in_with_a_provider_is_sent_to_enrol_by_default(): void
    {
        static::bootKernel(TwoFactorDefaultRequiredRolesTest::DEFAULT_KERNEL);
        $client = self::ssoClient();
        self::linkIdentity(self::createUser(['ROLE_CMS_EDITOR']), 'google', 'google-subject');

        self::signInWith($client, 'google');

        self::assertLandedOnLogin(['two_factor_enrolment' => '1', 'redirect' => '/']);
        self::assertResponseHasNoCookie('api_components');
        self::responseCookie(TwoFactorCookies::ENROLMENT);
    }

    public function test_an_admin_skipping_two_factor_set_up_signs_in_with_a_provider(): void
    {
        static::bootKernel(TwoFactorDefaultRequiredRolesTest::DEFAULT_KERNEL);
        $client = self::ssoClient();
        $user = self::createUser(['ROLE_CMS_EDITOR']);
        self::linkIdentity($user, 'google', 'google-subject');
        $manager = static::getEntityManager();
        $manager->find(User::class, $user->getId())?->setTwoFactorSetupSkippedAt(new \DateTimeImmutable('-1 day'));
        $manager->flush();
        static::rebootKernel();

        self::signInWith($client, 'google');

        self::assertSame(self::FRONT_END . '/', self::location());
        self::responseCookie('api_components');
        self::assertResponseHasNoCookie(TwoFactorCookies::ENROLMENT);
    }

    public function test_an_sso_only_user_cannot_sign_in_with_a_password(): void
    {
        $client = self::ssoClient();
        $user = self::createUser(['ROLE_USER']);
        self::linkIdentity($user, 'google', 'google-subject');
        self::updateUser($user, ['ssoOnly' => true]);

        self::signIn($client);

        self::assertResponseStatusCodeSame(401);
        self::assertResponseHasNoCookie('api_components');
        self::signInWith($client, 'google');
        self::assertSame(self::FRONT_END . '/', self::location());
    }

    public function test_an_sso_only_user_is_sent_no_password_reset(): void
    {
        $client = self::ssoClient();
        $user = self::createUser(['ROLE_USER']);
        self::linkIdentity($user, 'google', 'google-subject');
        self::updateUser($user, ['ssoOnly' => true]);

        $client->request('POST', self::API . '/password/reset/request/new_user', ['headers' => ['Origin' => 'http://www.website.com']]);

        self::assertResponseIsSuccessful();
        self::assertNoEmailSent();
        self::assertNull(self::reloadUser($user)->getNewPasswordConfirmationToken());
    }
}
