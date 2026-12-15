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
use Silverback\ApiComponentsBundle\Helper\Sso\Provider\MicrosoftProvider;
use Silverback\ApiComponentsBundle\Helper\Sso\StateCookie;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Stub\SsoProviderStub;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuthenticationTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\CookieTrait;

final class SsoCallbackTest extends FunctionalTestCase
{
    use AuthenticationTrait;
    use CookieTrait;
    use SsoTrait;

    public function test_a_state_that_does_not_match_the_cookie_is_refused(): void
    {
        $client = self::ssoClient();
        $authorization = self::start($client, 'google');
        self::provide('google', $authorization);
        self::setStateCookie($client, 'another-state');

        self::returnFrom($client, 'google', ['code' => 'provider-code', 'state' => $authorization['state']]);

        self::assertLandedOnLogin(['sso_error' => 'invalid_state']);
        self::assertSame([], SsoProviderStub::requests());
        self::assertSame(1, self::responseCookie(StateCookie::NAME)->getExpiresTime());
    }

    public function test_a_callback_without_the_state_cookie_is_refused(): void
    {
        $client = self::ssoClient();
        $authorization = self::start($client, 'google');
        $client->getKernelBrowser()->getCookieJar()->clear();

        self::returnFrom($client, 'google', ['code' => 'provider-code', 'state' => $authorization['state']]);

        self::assertLandedOnLogin(['sso_error' => 'invalid_state']);
    }

    public function test_a_state_is_used_once(): void
    {
        $client = self::ssoClient();
        self::linkIdentity(self::createUser(['ROLE_USER']), 'google', 'google-subject');
        $authorization = self::start($client, 'google');
        self::provide('google', $authorization);
        self::returnFrom($client, 'google', ['code' => 'provider-code', 'state' => $authorization['state']]);
        self::assertSame(self::FRONT_END . '/', self::location());
        self::setStateCookie($client, $authorization['state']);

        self::returnFrom($client, 'google', ['code' => 'provider-code', 'state' => $authorization['state']]);

        self::assertLandedOnLogin(['sso_error' => 'invalid_state']);
    }

    public function test_an_expired_request_is_refused(): void
    {
        $client = self::ssoClient();
        $authorization = self::start($client, 'google');
        static::getEntityManager()->getConnection()->executeStatement('UPDATE _acb_sso_authorization_request SET expires_at = ?', [(new \DateTimeImmutable('-1 second'))->format('Y-m-d H:i:s')]);

        self::returnFrom($client, 'google', ['code' => 'provider-code', 'state' => $authorization['state']]);

        self::assertLandedOnLogin(['sso_error' => 'invalid_state']);
    }

    public function test_a_state_started_for_another_provider_is_refused(): void
    {
        $client = self::ssoClient();
        $authorization = self::start($client, 'github');

        self::returnFrom($client, 'google', ['code' => 'provider-code', 'state' => $authorization['state']]);

        self::assertLandedOnLogin(['sso_error' => 'invalid_state']);
    }

    public function test_a_cancelled_sign_in_lands_on_the_login_page(): void
    {
        $client = self::ssoClient();
        $authorization = self::start($client, 'google');

        self::returnFrom($client, 'google', ['error' => 'access_denied', 'state' => $authorization['state']]);

        self::assertLandedOnLogin(['sso_error' => 'cancelled']);
        self::assertSame([], SsoProviderStub::requests());
    }

    public function test_any_other_provider_error_lands_as_a_provider_error(): void
    {
        $client = self::ssoClient();
        $authorization = self::start($client, 'google');

        self::returnFrom($client, 'google', ['error' => 'server_error', 'state' => $authorization['state']]);

        self::assertLandedOnLogin(['sso_error' => 'provider_error']);
    }

    public function test_the_code_is_exchanged_with_the_pkce_verifier_and_the_fixed_redirect_uri(): void
    {
        $client = self::ssoClient();
        self::linkIdentity(self::createUser(['ROLE_USER']), 'google', 'google-subject');

        self::signInWith($client, 'google');

        self::assertSame(self::FRONT_END . '/', self::location());
        $token = SsoProviderStub::requests()[0];
        self::assertSame('https://oauth2.googleapis.com/token', $token['url']);
        self::assertSame(['grant_type', 'code', 'client_id', 'client_secret', 'redirect_uri', 'code_verifier'], array_keys($token['body']));
        self::assertSame('provider-code', $token['body']['code']);
        self::assertSame('google-client-secret', $token['body']['client_secret']);
        self::assertSame('https://example.com/sso/google/callback', $token['body']['redirect_uri']);
    }

    public function test_a_verifier_the_provider_does_not_accept_is_refused(): void
    {
        $client = self::ssoClient();
        self::linkIdentity(self::createUser(['ROLE_USER']), 'google', 'google-subject');
        $authorization = self::start($client, 'google');
        self::provide('google', $authorization);
        SsoProviderStub::expectChallenge('another-challenge');

        self::returnFrom($client, 'google', ['code' => 'provider-code', 'state' => $authorization['state']]);

        self::assertLandedOnLogin(['sso_error' => 'provider_error']);
        self::assertResponseHasNoCookie('api_components');
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidClaims(): iterable
    {
        yield 'another issuer' => [['iss' => 'https://accounts.evil.example']];
        yield 'another audience' => [['aud' => 'another-client-id']];
        yield 'an expired token' => [['exp' => time() - 120]];
        yield 'no expiry' => [['exp' => null]];
        yield 'another nonce' => [['nonce' => 'another-nonce']];
        yield 'no subject' => [['sub' => '']];
    }

    /**
     * @param array<string, mixed> $claims
     */
    #[DataProvider('invalidClaims')]
    public function test_an_id_token_with_wrong_claims_is_refused(array $claims): void
    {
        $client = self::ssoClient();
        self::linkIdentity(self::createUser(['ROLE_USER']), 'google', 'google-subject');
        $authorization = self::start($client, 'google');
        SsoProviderStub::willIssue('google', array_filter(array_replace(self::claimsFor('google', $authorization['nonce']), $claims), static fn (mixed $value): bool => null !== $value));

        self::returnFrom($client, 'google', ['code' => 'provider-code', 'state' => $authorization['state']]);

        self::assertLandedOnLogin(['sso_error' => 'provider_error']);
        self::assertResponseHasNoCookie('api_components');
    }

    /**
     * @return iterable<string, array{array<string, string>, ?string}>
     */
    public static function invalidSignatures(): iterable
    {
        yield 'a key the provider does not publish' => [['alg' => 'RS256', 'kid' => SsoProviderStub::KID], 'other'];
        yield 'an unknown key id' => [['alg' => 'RS256', 'kid' => 'unknown-key'], null];
        yield 'no algorithm' => [['alg' => 'none', 'kid' => SsoProviderStub::KID], null];
        yield 'a symmetric algorithm' => [['alg' => 'HS256', 'kid' => SsoProviderStub::KID], null];
        yield 'no key id' => [['alg' => 'RS256'], null];
    }

    /**
     * @param array<string, string> $header
     */
    #[DataProvider('invalidSignatures')]
    public function test_an_id_token_not_signed_by_the_provider_is_refused(array $header, ?string $key): void
    {
        $client = self::ssoClient();
        self::linkIdentity(self::createUser(['ROLE_USER']), 'google', 'google-subject');
        $authorization = self::start($client, 'google');
        SsoProviderStub::willReturnIdToken('google', SsoProviderStub::idToken(self::claimsFor('google', $authorization['nonce']), $header, null === $key ? null : SsoProviderStub::otherPrivateKey()));

        self::returnFrom($client, 'google', ['code' => 'provider-code', 'state' => $authorization['state']]);

        self::assertLandedOnLogin(['sso_error' => 'provider_error']);
        self::assertResponseHasNoCookie('api_components');
    }

    public function test_google_accepts_both_of_its_issuers(): void
    {
        $client = self::ssoClient();
        self::linkIdentity(self::createUser(['ROLE_USER']), 'google', 'google-subject');

        self::signInWith($client, 'google', ['iss' => 'accounts.google.com']);

        self::assertSame(self::FRONT_END . '/', self::location());
        self::responseCookie('api_components');
    }

    public function test_microsoft_checks_the_issuer_of_the_tenant_the_token_names(): void
    {
        $client = self::ssoClient();
        self::linkIdentity(self::createUser(['ROLE_USER']), 'microsoft', self::TENANT . ':' . self::OBJECT_ID);

        self::signInWith($client, 'microsoft', ['iss' => MicrosoftProvider::BASE_URL . self::OTHER_TENANT . '/v2.0']);
        self::assertLandedOnLogin(['sso_error' => 'provider_error']);

        self::signInWith($client, 'microsoft');
        self::assertSame(self::FRONT_END . '/', self::location());
    }

    public function test_microsoft_links_a_first_sign_in_only_when_the_token_says_the_email_domain_is_verified(): void
    {
        $client = self::ssoClient();
        $user = self::createUser(['ROLE_USER']);

        self::signInWith($client, 'microsoft');
        self::assertLandedOnLogin(['sso_error' => 'unknown_account']);

        self::signInWith($client, 'microsoft', ['xms_edov' => true]);
        self::assertSame(self::FRONT_END . '/', self::location());
        self::assertSame([['microsoft', self::TENANT . ':' . self::OBJECT_ID]], array_map(static fn ($identity): array => [$identity->provider, $identity->subject], self::identities($user)));
    }

    public function test_microsoft_refuses_a_tenant_outside_the_allowed_tenants(): void
    {
        $client = self::ssoClient();
        self::linkIdentity(self::createUser(['ROLE_USER']), 'microsoft', self::OTHER_TENANT . ':' . self::OBJECT_ID);

        self::signInWith($client, 'microsoft', ['iss' => MicrosoftProvider::BASE_URL . self::OTHER_TENANT . '/v2.0', 'tid' => self::OTHER_TENANT]);

        self::assertLandedOnLogin(['sso_error' => 'provider_error']);
    }

    public function test_microsoft_organizations_refuses_a_personal_account(): void
    {
        $client = self::ssoClient();
        self::linkIdentity(self::createUser(['ROLE_USER']), 'microsoft', MicrosoftProvider::CONSUMERS_TENANT_ID . ':' . self::OBJECT_ID);

        self::signInWith($client, 'microsoft', ['iss' => MicrosoftProvider::BASE_URL . MicrosoftProvider::CONSUMERS_TENANT_ID . '/v2.0', 'tid' => MicrosoftProvider::CONSUMERS_TENANT_ID]);

        self::assertLandedOnLogin(['sso_error' => 'provider_error']);
    }

    public function test_microsoft_common_accepts_a_personal_account_of_an_allowed_tenant(): void
    {
        static::bootKernel(['bundleConfig' => ['sso' => ['microsoft' => ['tenant' => 'common']]]]);
        $client = self::ssoClient();
        self::linkIdentity(self::createUser(['ROLE_USER']), 'microsoft', MicrosoftProvider::CONSUMERS_TENANT_ID . ':' . self::OBJECT_ID);

        self::signInWith($client, 'microsoft', ['iss' => MicrosoftProvider::BASE_URL . MicrosoftProvider::CONSUMERS_TENANT_ID . '/v2.0', 'tid' => MicrosoftProvider::CONSUMERS_TENANT_ID]);

        self::assertSame(self::FRONT_END . '/', self::location());
        self::assertStringStartsWith('https://login.microsoftonline.com/common/oauth2/v2.0/token', SsoProviderStub::requests()[0]['url']);
    }

    public function test_github_signs_in_by_its_numeric_user_id(): void
    {
        $client = self::ssoClient();
        self::linkIdentity(self::createUser(['ROLE_USER']), 'github', '583231');
        self::gitHubAccount(583231, 'somebody-else@example.org');

        self::signInWith($client, 'github');

        self::assertSame(self::FRONT_END . '/', self::location());
        self::assertSame(['https://github.com/login/oauth/access_token', 'https://api.github.com/user', 'https://api.github.com/user/emails'], array_column(SsoProviderStub::requests(), 'url'));
        self::assertSame(['client_id', 'client_secret', 'code', 'redirect_uri', 'code_verifier'], array_keys(SsoProviderStub::requests()[0]['body']));
    }

    public function test_a_github_token_error_is_a_provider_error(): void
    {
        $client = self::ssoClient();
        self::linkIdentity(self::createUser(['ROLE_USER']), 'github', '583231');
        self::gitHubAccount();
        SsoProviderStub::failTokenRequestWith('bad_verification_code');

        self::signInWith($client, 'github');

        self::assertLandedOnLogin(['sso_error' => 'provider_error']);
    }

    public function test_callbacks_are_limited_per_network(): void
    {
        $client = self::ssoClient();
        $authorization = self::start($client, 'google');
        $counter = static::getContainer()->get('silverback.api_components.security.attempt_counter');
        $client->getKernelBrowser()->setServerParameter('REMOTE_ADDR', '192.0.2.10');
        for ($i = 0; $i < 60; ++$i) {
            $counter->consume('sso:c000020a', 60, 300);
        }
        static::rebootKernel();

        self::returnFrom($client, 'google', ['code' => 'provider-code', 'state' => $authorization['state']]);

        self::assertLandedOnLogin(['sso_error' => 'too_many_requests']);
    }
}
