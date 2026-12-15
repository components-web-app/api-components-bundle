<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Helper\Sso\Provider;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Helper\Sso\Provider\MicrosoftProvider;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Stub\SsoProviderStub;

final class MicrosoftProviderTest extends TestCase
{
    use ProviderHarnessTrait;

    private const string TENANT = '11111111-1111-4111-8111-111111111111';
    private const string OTHER_TENANT = '22222222-2222-4222-8222-222222222222';
    private const string CONSUMERS = MicrosoftProvider::CONSUMERS_TENANT_ID;

    public function test_the_authorization_url_is_the_configured_tenants(): void
    {
        $url = self::provider('organizations')->authorizationUrl(self::REDIRECT_URI, 'state', 'challenge', 'nonce');

        self::assertStringStartsWith('https://login.microsoftonline.com/organizations/oauth2/v2.0/authorize?response_type=code&', $url);
        self::assertSame(['response_type' => 'code', 'response_mode' => 'query', 'client_id' => 'client', 'redirect_uri' => self::REDIRECT_URI, 'scope' => 'openid email profile', 'state' => 'state', 'code_challenge' => 'challenge', 'code_challenge_method' => 'S256', 'nonce' => 'nonce', 'prompt' => 'select_account'], self::query($url));
        self::assertSame('microsoft', self::provider()->id());
    }

    public function test_the_subject_is_the_tenant_and_the_lower_cased_object_id(): void
    {
        SsoProviderStub::willIssue('microsoft', ['oid' => 'AAAAAAAA-0000-4000-8000-000000000000', 'email' => 'user@example.com', 'xms_edov' => true] + self::claims(self::TENANT));

        $identity = self::provider()->identify('code', 'verifier', 'nonce', self::REDIRECT_URI);

        self::assertSame([self::TENANT . ':aaaaaaaa-0000-4000-8000-000000000000', 'user@example.com', 'user@example.com', true], [$identity->subject, $identity->email, $identity->verifiedEmail, $identity->isAutoLinkAllowed]);
        self::assertSame('https://login.microsoftonline.com/organizations/oauth2/v2.0/token', SsoProviderStub::requests()[0]['url']);
        self::assertSame(['grant_type' => 'authorization_code', 'code' => 'code', 'client_id' => 'client', 'client_secret' => 'secret', 'redirect_uri' => self::REDIRECT_URI, 'code_verifier' => 'verifier', 'scope' => 'openid email profile'], SsoProviderStub::requests()[0]['body']);
        self::assertSame('https://login.microsoftonline.com/organizations/discovery/v2.0/keys', SsoProviderStub::requests()[1]['url']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, ?string, ?string, bool}>
     */
    public static function emails(): iterable
    {
        yield 'a listed tenant in an allowed domain' => [['email' => 'user@example.com', 'xms_edov' => true], 'user@example.com', 'user@example.com', true];
        yield 'a listed tenant in another domain' => [['email' => 'user@other.com', 'xms_edov' => true], 'user@other.com', 'user@other.com', false];
        yield 'no domain verification claim' => [['email' => 'user@example.com'], 'user@example.com', null, false];
        yield 'an unverified domain' => [['email' => 'user@example.com', 'xms_edov' => false], 'user@example.com', null, false];
        yield 'a domain verification claim that is not a boolean' => [['email' => 'user@example.com', 'xms_edov' => 'true'], 'user@example.com', null, false];
        yield 'the preferred username is shown but never verified' => [['preferred_username' => 'user@example.com', 'xms_edov' => true], 'user@example.com', null, false];
        yield 'a preferred username that is not an address' => [['preferred_username' => '+441234', 'xms_edov' => true], null, null, false];
        yield 'the email before the preferred username' => [['email' => 'a@example.com', 'preferred_username' => 'b@example.com', 'xms_edov' => true], 'a@example.com', 'a@example.com', true];
    }

    /**
     * @param array<string, mixed> $claims
     */
    #[DataProvider('emails')]
    public function test_only_the_email_claim_of_a_listed_tenant_with_a_verified_domain_is_verified(array $claims, ?string $email, ?string $verifiedEmail, bool $isAutoLinkAllowed): void
    {
        SsoProviderStub::willIssue('microsoft', $claims + self::claims(self::TENANT));

        $identity = self::provider()->identify('code', 'verifier', 'nonce', self::REDIRECT_URI);

        self::assertSame([$email, $verifiedEmail, $isAutoLinkAllowed], [$identity->email, $identity->verifiedEmail, $identity->isAutoLinkAllowed]);
    }

    public function test_an_email_of_a_tenant_that_is_not_listed_is_never_verified(): void
    {
        SsoProviderStub::willIssue('microsoft', ['email' => 'user@example.com', 'xms_edov' => true] + self::claims(self::OTHER_TENANT));

        $identity = self::provider('organizations', [])->identify('code', 'verifier', 'nonce', self::REDIRECT_URI);

        self::assertSame(['user@example.com', null, false], [$identity->email, $identity->verifiedEmail, $identity->isAutoLinkAllowed]);
    }

    /**
     * @return iterable<string, array{string, list<string>, array<string, mixed>, bool}>
     */
    public static function issuers(): iterable
    {
        $issuer = static fn (string $tid): array => ['tid' => $tid, 'iss' => 'https://login.microsoftonline.com/' . $tid . '/v2.0'];
        yield 'common, any tenant' => ['common', [], $issuer(self::OTHER_TENANT), true];
        yield 'common, a personal account' => ['common', [], $issuer(self::CONSUMERS), true];
        yield 'organizations, a work account' => ['organizations', [], $issuer(self::OTHER_TENANT), true];
        yield 'organizations, a personal account' => ['organizations', [], $issuer(self::CONSUMERS), false];
        yield 'consumers, a personal account' => ['consumers', [], $issuer(self::CONSUMERS), true];
        yield 'consumers, a work account' => ['consumers', [], $issuer(self::OTHER_TENANT), false];
        yield 'one tenant, that tenant' => [self::TENANT, [], $issuer(self::TENANT), true];
        yield 'one tenant, another tenant' => [self::TENANT, [], $issuer(self::OTHER_TENANT), false];
        yield 'a listed tenant' => ['common', [self::TENANT], $issuer(self::TENANT), true];
        yield 'a tenant that is not listed' => ['common', [self::TENANT], $issuer(self::OTHER_TENANT), false];
        yield 'an issuer of another tenant' => ['common', [], ['tid' => self::TENANT, 'iss' => 'https://login.microsoftonline.com/' . self::OTHER_TENANT . '/v2.0'], false];
        yield 'a version 1 issuer' => ['common', [], ['tid' => self::TENANT, 'iss' => 'https://sts.windows.net/' . self::TENANT . '/'], false];
        yield 'a tenant that is not a guid' => ['common', [], $issuer('{tenantid}'), false];
        yield 'an upper-case tenant' => ['common', [], $issuer('AAAAAAAA-1111-4111-8111-111111111111'), false];
        yield 'no tenant' => ['common', [], ['iss' => 'https://login.microsoftonline.com//v2.0'], false];
    }

    /**
     * @param list<string>         $allowedTenants
     * @param array<string, mixed> $claims
     */
    #[DataProvider('issuers')]
    public function test_the_issuer_must_be_the_tokens_own_tenant_and_one_the_configuration_allows(string $tenant, array $allowedTenants, array $claims, bool $isIssuer): void
    {
        self::assertSame($isIssuer, self::provider($tenant, $allowedTenants)->isIssuer($claims));
    }

    /**
     * @return iterable<string, array{mixed, bool}>
     */
    public static function tenants(): iterable
    {
        yield 'common' => ['common', true];
        yield 'organizations' => ['organizations', true];
        yield 'consumers' => ['consumers', true];
        yield 'a tenant id' => [self::TENANT, true];
        yield 'an upper-case tenant id' => ['AAAAAAAA-1111-4111-8111-111111111111', false];
        yield 'a domain' => ['contoso.onmicrosoft.com', false];
        yield 'a path' => ['common/../x', false];
        yield 'not a string' => [1, false];
    }

    #[DataProvider('tenants')]
    public function test_only_a_keyword_or_a_tenant_id_is_a_tenant(mixed $tenant, bool $isTenant): void
    {
        self::assertSame($isTenant, MicrosoftProvider::isTenant($tenant));
    }

    public function test_a_token_without_an_object_id_is_refused(): void
    {
        SsoProviderStub::willIssue('microsoft', ['oid' => ''] + self::claims(self::TENANT));
        $this->expectExceptionMessage('The Microsoft ID token has no object id.');

        self::provider()->identify('code', 'verifier', 'nonce', self::REDIRECT_URI);
    }

    public function test_a_token_answer_without_an_id_token_is_refused(): void
    {
        SsoProviderStub::willReturnIdToken('microsoft', null);
        $this->expectExceptionMessage('Microsoft returned no ID token.');

        self::provider()->identify('code', 'verifier', 'nonce', self::REDIRECT_URI);
    }

    public function test_a_reauthentication_asks_microsoft_for_a_fresh_sign_in_and_reads_when_it_happened(): void
    {
        $url = self::provider()->authorizationUrl(self::REDIRECT_URI, 'state', 'challenge', 'nonce', true);
        SsoProviderStub::willIssue('microsoft', ['auth_time' => 1765281600] + self::claims(self::TENANT));

        self::assertSame(['prompt' => 'login', 'max_age' => '0'], array_intersect_key(self::query($url), ['prompt' => true, 'max_age' => true]));
        self::assertTrue(self::provider()->reportsAuthenticationTime());
        self::assertSame(1765281600, self::provider()->identify('code', 'verifier', 'nonce', self::REDIRECT_URI)->authenticatedAt);
    }

    /**
     * @return array<string, mixed>
     */
    private static function claims(string $tenant): array
    {
        return ['tid' => $tenant, 'oid' => '33333333-3333-4333-8333-333333333333'] + self::baseClaims('https://login.microsoftonline.com/' . $tenant . '/v2.0', 'client');
    }

    /**
     * @param list<string> $allowedTenants
     */
    private static function provider(string $tenant = 'organizations', array $allowedTenants = [self::TENANT]): MicrosoftProvider
    {
        return new MicrosoftProvider(self::http(), self::idTokens(), 'client', 'secret', $tenant, $allowedTenants, ['example.com']);
    }
}
