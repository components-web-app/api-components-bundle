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
use Silverback\ApiComponentsBundle\Exception\ProviderException;
use Silverback\ApiComponentsBundle\Helper\Sso\Oidc\OidcDiscovery;
use Silverback\ApiComponentsBundle\Helper\Sso\Provider\OidcProvider;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Stub\SsoProviderStub;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;

final class OidcProviderTest extends TestCase
{
    use ProviderHarnessTrait;

    public function test_the_authorization_url_uses_the_discovered_endpoint_and_the_configured_scopes(): void
    {
        $provider = self::provider(scopes: ['openid', 'email', 'groups']);

        $url = $provider->authorizationUrl(self::REDIRECT_URI, 'st ate', 'challenge', 'nonce');

        self::assertStringStartsWith(SsoProviderStub::OIDC_AUTHORIZATION_ENDPOINT . '?response_type=code&client_id=client&redirect_uri=https%3A%2F%2Fapi.example%2Fsso%2Fx%2Fcallback&scope=openid%20email%20groups&state=st%20ate&', $url);
        self::assertSame(['response_type' => 'code', 'client_id' => 'client', 'redirect_uri' => self::REDIRECT_URI, 'scope' => 'openid email groups', 'state' => 'st ate', 'code_challenge' => 'challenge', 'code_challenge_method' => 'S256', 'nonce' => 'nonce'], self::query($url));
        self::assertSame(['acme', 'Acme sign-in'], [$provider->id(), $provider->label()]);
        self::assertTrue($provider->reportsAuthenticationTime());
    }

    public function test_a_reauthentication_asks_for_a_fresh_sign_in(): void
    {
        $url = self::provider()->authorizationUrl(self::REDIRECT_URI, 'state', 'challenge', 'nonce', true);

        self::assertSame(['login', '0', 'openid email profile'], [self::query($url)['prompt'], self::query($url)['max_age'], self::query($url)['scope']]);
    }

    public function test_an_authorization_endpoint_with_a_query_keeps_it(): void
    {
        SsoProviderStub::discoveryDocumentWith(['authorization_endpoint' => SsoProviderStub::OIDC_AUTHORIZATION_ENDPOINT . '?kc_idp_hint=corp']);

        $url = self::provider()->authorizationUrl(self::REDIRECT_URI, 'state', 'challenge', 'nonce');

        self::assertStringStartsWith(SsoProviderStub::OIDC_AUTHORIZATION_ENDPOINT . '?kc_idp_hint=corp&response_type=code&', $url);
    }

    public function test_a_failed_discovery_fails_the_start_and_the_callback(): void
    {
        SsoProviderStub::takeDiscoveryDown();
        $provider = self::provider();

        try {
            $provider->authorizationUrl(self::REDIRECT_URI, 'state', 'challenge', 'nonce');
            self::fail('The start succeeded.');
        } catch (ProviderException) {
        }
        $this->expectException(ProviderException::class);
        $provider->identify('code', 'verifier', 'nonce', self::REDIRECT_URI);
    }

    public function test_the_code_is_exchanged_at_the_discovered_token_endpoint_and_the_id_token_read(): void
    {
        SsoProviderStub::willIssue('acme', ['email' => 'user@Example.com', 'email_verified' => true, 'auth_time' => 1700000000] + self::claims());

        $identity = self::provider()->identify('code', 'verifier', 'nonce', self::REDIRECT_URI);

        self::assertSame(['subject', 'user@Example.com', 'user@Example.com', true, 1700000000], [$identity->subject, $identity->email, $identity->verifiedEmail, $identity->isAutoLinkAllowed, $identity->authenticatedAt]);
        $token = SsoProviderStub::requests()[1];
        self::assertSame(['POST', SsoProviderStub::OIDC_TOKEN_ENDPOINT], [$token['method'], $token['url']]);
        self::assertSame(['grant_type' => 'authorization_code', 'code' => 'code', 'client_id' => 'client', 'client_secret' => 'key', 'redirect_uri' => self::REDIRECT_URI, 'code_verifier' => 'verifier'], $token['body']);
        self::assertSame(SsoProviderStub::OIDC_JWKS_URI, SsoProviderStub::requests()[2]['url']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, bool, ?string, bool}>
     */
    public static function emails(): iterable
    {
        yield 'verified' => [['email' => 'user@example.com', 'email_verified' => true], false, 'user@example.com', true];
        yield 'unverified' => [['email' => 'user@example.com', 'email_verified' => false], false, null, false];
        yield 'verified as a string' => [['email' => 'user@example.com', 'email_verified' => 'true'], false, null, false];
        yield 'no verified claim' => [['email' => 'user@example.com'], false, null, false];
        yield 'no verified claim from a trusted provider' => [['email' => 'user@example.com'], true, 'user@example.com', true];
        yield 'unverified from a trusted provider' => [['email' => 'user@example.com', 'email_verified' => false], true, null, false];
        yield 'a domain that is not allowed' => [['email' => 'user@other.com', 'email_verified' => true], false, 'user@other.com', false];
        yield 'no email' => [['email_verified' => true], false, null, false];
        yield 'an empty email' => [['email' => '', 'email_verified' => true], false, null, false];
    }

    /**
     * @param array<string, mixed> $claims
     */
    #[DataProvider('emails')]
    public function test_only_an_email_the_provider_vouches_for_links_in_an_allowed_domain(array $claims, bool $isTrusted, ?string $verifiedEmail, bool $isAutoLinkAllowed): void
    {
        SsoProviderStub::willIssue('acme', $claims + self::claims());

        $identity = self::provider(isEmailTrusted: $isTrusted)->identify('code', 'verifier', 'nonce', self::REDIRECT_URI);

        self::assertSame([$verifiedEmail, $isAutoLinkAllowed], [$identity->verifiedEmail, $identity->isAutoLinkAllowed]);
    }

    public function test_auto_link_off_never_links_by_email(): void
    {
        SsoProviderStub::willIssue('acme', ['email' => 'user@example.com', 'email_verified' => true] + self::claims());

        $identity = self::provider(isAutoLinkEnabled: false)->identify('code', 'verifier', 'nonce', self::REDIRECT_URI);

        self::assertSame(['user@example.com', false], [$identity->verifiedEmail, $identity->isAutoLinkAllowed]);
    }

    public function test_the_claims_are_read_from_the_configured_names(): void
    {
        SsoProviderStub::willIssue('acme', ['oid' => 42, 'mail' => 'user@example.com', 'mail_ok' => true, 'email' => 'other@example.com', 'email_verified' => false] + self::claims());

        $identity = self::provider(claims: ['subject' => 'oid', 'email' => 'mail', 'email_verified' => 'mail_ok'])->identify('code', 'verifier', 'nonce', self::REDIRECT_URI);

        self::assertSame(['42', 'user@example.com', 'user@example.com'], [$identity->subject, $identity->email, $identity->verifiedEmail]);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function refusedTokens(): iterable
    {
        yield 'another issuer' => [['iss' => 'https://idp.example.org/realms/other'], 'The ID token is not from the expected issuer.'];
        yield 'the issuer with a trailing slash' => [['iss' => SsoProviderStub::OIDC_ISSUER . '/'], 'The ID token is not from the expected issuer.'];
        yield 'another audience' => [['aud' => 'another-client'], 'The ID token is not valid.'];
        yield 'another nonce' => [['nonce' => 'replayed'], 'The ID token is not valid.'];
        yield 'no configured subject' => [['oid' => ''], 'The Acme sign-in ID token has no oid claim.'];
        yield 'a configured subject that is not a string' => [['oid' => ['x']], 'The Acme sign-in ID token has no oid claim.'];
    }

    /**
     * @param array<string, mixed> $claims
     */
    #[DataProvider('refusedTokens')]
    public function test_an_id_token_not_meant_for_this_client_is_refused(array $claims, string $message): void
    {
        SsoProviderStub::willIssue('acme', array_replace(['oid' => 'object'] + self::claims(), $claims));

        $this->expectException(ProviderException::class);
        $this->expectExceptionMessage($message);

        self::provider(claims: ['subject' => 'oid'] + OidcProvider::DEFAULT_CLAIMS)->identify('code', 'verifier', 'nonce', self::REDIRECT_URI);
    }

    public function test_a_token_response_without_an_id_token_is_refused(): void
    {
        SsoProviderStub::willReturnIdToken('acme', null);

        $this->expectException(ProviderException::class);
        $this->expectExceptionMessage('Acme sign-in returned no ID token.');

        self::provider()->identify('code', 'verifier', 'nonce', self::REDIRECT_URI);
    }

    /**
     * @return iterable<string, array{mixed, bool}>
     */
    public static function names(): iterable
    {
        yield 'lower case' => ['okta', true];
        yield 'with digits, dashes and underscores' => ['my-idp_2', true];
        yield '32 characters' => ['a' . str_repeat('b', 31), true];
        yield '33 characters' => ['a' . str_repeat('b', 32), false];
        yield 'a preset' => ['google', false];
        yield 'another preset' => ['github', false];
        yield 'a leading digit' => ['2fa', false];
        yield 'a leading dash' => ['-okta', false];
        yield 'upper case' => ['Okta', false];
        yield 'a trailing newline' => ["okta\n", false];
        yield 'empty' => ['', false];
        yield 'not a string' => [1, false];
    }

    #[DataProvider('names')]
    public function test_a_name_is_lower_case_short_and_never_a_presets(mixed $name, bool $isName): void
    {
        self::assertSame($isName, OidcProvider::isName($name));
    }

    /**
     * @param list<string>                                                  $scopes
     * @param array{subject: string, email: string, email_verified: string} $claims
     */
    private static function provider(array $scopes = OidcProvider::DEFAULT_SCOPES, array $claims = OidcProvider::DEFAULT_CLAIMS, bool $isAutoLinkEnabled = true, bool $isEmailTrusted = false): OidcProvider
    {
        return new OidcProvider(
            'acme',
            'Acme sign-in',
            new OidcDiscovery(new MockHttpClient(new SsoProviderStub()), new ArrayAdapter()),
            self::http(),
            self::idTokens(),
            SsoProviderStub::OIDC_ISSUER,
            'client',
            'key',
            $scopes,
            $claims,
            ['example.com'],
            $isAutoLinkEnabled,
            $isEmailTrusted,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function claims(): array
    {
        return self::baseClaims(SsoProviderStub::OIDC_ISSUER, 'client');
    }
}
