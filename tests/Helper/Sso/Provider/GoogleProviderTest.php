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
use Silverback\ApiComponentsBundle\Helper\Sso\Provider\GoogleProvider;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Stub\SsoProviderStub;

final class GoogleProviderTest extends TestCase
{
    use ProviderHarnessTrait;

    public function test_the_authorization_url_asks_for_a_code_with_pkce_and_a_nonce(): void
    {
        $url = self::provider()->authorizationUrl(self::REDIRECT_URI, 'st ate', 'challenge', 'nonce');

        self::assertStringStartsWith(GoogleProvider::AUTHORIZE_URL . '?response_type=code&client_id=client&redirect_uri=https%3A%2F%2Fapi.example%2Fsso%2Fx%2Fcallback&scope=openid%20email&state=st%20ate&', $url);
        self::assertSame(['response_type' => 'code', 'client_id' => 'client', 'redirect_uri' => self::REDIRECT_URI, 'scope' => 'openid email', 'state' => 'st ate', 'code_challenge' => 'challenge', 'code_challenge_method' => 'S256', 'nonce' => 'nonce', 'prompt' => 'select_account'], self::query($url));
        self::assertSame('google', self::provider()->id());
    }

    public function test_the_code_is_exchanged_and_the_id_token_read(): void
    {
        SsoProviderStub::willIssue('google', ['email' => 'user@example.com', 'email_verified' => true, 'hd' => 'Example.com'] + self::claims());

        $identity = self::provider()->identify('code', 'verifier', 'nonce', self::REDIRECT_URI);

        self::assertSame(['subject', 'user@example.com', 'user@example.com', true], [$identity->subject, $identity->email, $identity->verifiedEmail, $identity->isAutoLinkAllowed]);
        self::assertSame(['grant_type' => 'authorization_code', 'code' => 'code', 'client_id' => 'client', 'client_secret' => 'secret', 'redirect_uri' => self::REDIRECT_URI, 'code_verifier' => 'verifier'], SsoProviderStub::requests()[0]['body']);
        self::assertSame(GoogleProvider::TOKEN_URL, SsoProviderStub::requests()[0]['url']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, ?string, bool}>
     */
    public static function emails(): iterable
    {
        yield 'unverified' => [['email' => 'user@example.com', 'email_verified' => false, 'hd' => 'example.com'], null, false];
        yield 'verified as a string' => [['email' => 'user@example.com', 'email_verified' => 'true', 'hd' => 'example.com'], null, false];
        yield 'no hosted domain' => [['email' => 'user@example.com', 'email_verified' => true], 'user@example.com', false];
        yield 'a hosted domain that is not the email domain' => [['email' => 'user@example.com', 'email_verified' => true, 'hd' => 'other.com'], 'user@example.com', false];
        yield 'a domain that is not allowed' => [['email' => 'user@other.com', 'email_verified' => true, 'hd' => 'other.com'], 'user@other.com', false];
        yield 'no email' => [['email_verified' => true, 'hd' => 'example.com'], null, false];
    }

    /**
     * @param array<string, mixed> $claims
     */
    #[DataProvider('emails')]
    public function test_only_a_verified_email_of_an_allowed_hosted_domain_links(array $claims, ?string $verifiedEmail, bool $isAutoLinkAllowed): void
    {
        SsoProviderStub::willIssue('google', $claims + self::claims());

        $identity = self::provider()->identify('code', 'verifier', 'nonce', self::REDIRECT_URI);

        self::assertSame([$verifiedEmail, $isAutoLinkAllowed], [$identity->verifiedEmail, $identity->isAutoLinkAllowed]);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function issuers(): iterable
    {
        yield 'the https issuer' => ['https://accounts.google.com', true];
        yield 'the bare issuer' => ['accounts.google.com', true];
        yield 'another issuer' => ['https://accounts.google.com.evil', false];
    }

    #[DataProvider('issuers')]
    public function test_only_googles_issuers_are_accepted(string $issuer, bool $isAccepted): void
    {
        SsoProviderStub::willIssue('google', ['iss' => $issuer] + self::claims());
        if (!$isAccepted) {
            $this->expectException(ProviderException::class);
        }

        self::assertSame('subject', self::provider()->identify('code', 'verifier', 'nonce', self::REDIRECT_URI)->subject);
    }

    public function test_a_token_answer_without_an_id_token_is_refused(): void
    {
        SsoProviderStub::willReturnIdToken('google', null);
        $this->expectExceptionMessage('Google returned no ID token.');

        self::provider()->identify('code', 'verifier', 'nonce', self::REDIRECT_URI);
    }

    /**
     * @return array<string, mixed>
     */
    public function test_a_reauthentication_asks_google_for_a_fresh_sign_in(): void
    {
        $url = self::provider()->authorizationUrl(self::REDIRECT_URI, 'state', 'challenge', 'nonce', true);

        self::assertSame(['response_type' => 'code', 'client_id' => 'client', 'redirect_uri' => self::REDIRECT_URI, 'scope' => 'openid email', 'state' => 'state', 'code_challenge' => 'challenge', 'code_challenge_method' => 'S256', 'nonce' => 'nonce', 'prompt' => 'login', 'max_age' => '0'], self::query($url));
        self::assertTrue(self::provider()->reportsAuthenticationTime());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, ?int}>
     */
    public static function authenticationTimes(): iterable
    {
        yield 'a time' => [['auth_time' => 1765281600], 1765281600];
        yield 'none' => [[], null];
        yield 'a string' => [['auth_time' => '1765281600'], null];
    }

    /**
     * @param array<string, mixed> $claims
     */
    #[DataProvider('authenticationTimes')]
    public function test_the_time_google_last_authenticated_the_user_is_read_from_auth_time(array $claims, ?int $authenticatedAt): void
    {
        SsoProviderStub::willIssue('google', $claims + self::claims());

        self::assertSame($authenticatedAt, self::provider()->identify('code', 'verifier', 'nonce', self::REDIRECT_URI)->authenticatedAt);
    }

    private static function claims(): array
    {
        return self::baseClaims('https://accounts.google.com', 'client');
    }

    private static function provider(): GoogleProvider
    {
        return new GoogleProvider(self::http(), self::idTokens(), 'client', 'secret', ['example.com']);
    }
}
