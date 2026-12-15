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
use Silverback\ApiComponentsBundle\Helper\Sso\Provider\GitHubProvider;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Stub\SsoProviderStub;

final class GitHubProviderTest extends TestCase
{
    use ProviderHarnessTrait;

    public function test_the_authorization_url_asks_for_a_code_with_pkce_and_no_sign_up(): void
    {
        $url = self::provider()->authorizationUrl(self::REDIRECT_URI, 'state', 'challenge', 'nonce');

        self::assertStringStartsWith(GitHubProvider::AUTHORIZE_URL . '?client_id=client&', $url);
        self::assertSame(['client_id' => 'client', 'redirect_uri' => self::REDIRECT_URI, 'scope' => 'read:user user:email', 'state' => 'state', 'code_challenge' => 'challenge', 'code_challenge_method' => 'S256', 'allow_signup' => 'false'], self::query($url));
        self::assertSame('github', self::provider()->id());
    }

    public function test_a_reauthentication_can_only_ask_github_to_show_its_account_picker(): void
    {
        $url = self::provider()->authorizationUrl(self::REDIRECT_URI, 'state', 'challenge', 'nonce', true);
        SsoProviderStub::gitHubAccount(['id' => 42], []);

        self::assertSame(['client_id' => 'client', 'redirect_uri' => self::REDIRECT_URI, 'scope' => 'read:user user:email', 'state' => 'state', 'code_challenge' => 'challenge', 'code_challenge_method' => 'S256', 'allow_signup' => 'false', 'prompt' => 'select_account'], self::query($url));
        self::assertFalse(self::provider()->reportsAuthenticationTime());
        self::assertNull(self::provider()->identify('code', 'verifier', 'nonce', self::REDIRECT_URI)->authenticatedAt);
    }

    public function test_the_user_is_its_numeric_id_with_its_primary_verified_email_which_vouches_for_nothing(): void
    {
        SsoProviderStub::gitHubAccount(['id' => 42, 'login' => 'octocat'], [['email' => 'user@example.com', 'primary' => true, 'verified' => true]]);

        $identity = self::provider()->identify('code', 'verifier', 'nonce', self::REDIRECT_URI);

        self::assertSame(['42', 'user@example.com', null, false], [$identity->subject, $identity->email, $identity->verifiedEmail, $identity->isAutoLinkAllowed]);
        self::assertSame(['client_id' => 'client', 'client_secret' => 'secret', 'code' => 'code', 'redirect_uri' => self::REDIRECT_URI, 'code_verifier' => 'verifier'], SsoProviderStub::requests()[0]['body']);
        self::assertSame([GitHubProvider::TOKEN_URL, GitHubProvider::USER_URL, GitHubProvider::EMAILS_URL], array_column(SsoProviderStub::requests(), 'url'));
    }

    /**
     * @return iterable<string, array{list<mixed>, ?string}>
     */
    public static function emails(): iterable
    {
        yield 'the primary verified email' => [[['email' => 'a@x.com', 'primary' => false, 'verified' => true], ['email' => 'b@x.com', 'primary' => true, 'verified' => true]], 'b@x.com'];
        yield 'an unverified primary' => [[['email' => 'a@x.com', 'primary' => true, 'verified' => false]], null];
        yield 'verified but not primary' => [[['email' => 'a@x.com', 'primary' => false, 'verified' => true]], null];
        yield 'truthy flags' => [[['email' => 'a@x.com', 'primary' => 1, 'verified' => 'true']], null];
        yield 'an email that is not a string' => [[['email' => null, 'primary' => true, 'verified' => true]], null];
        yield 'an entry that is not an object' => [['a@x.com'], null];
        yield 'none' => [[], null];
    }

    /**
     * @param list<mixed> $emails
     */
    #[DataProvider('emails')]
    public function test_only_the_primary_verified_email_is_taken(array $emails, ?string $email): void
    {
        self::assertSame($email, GitHubProvider::primaryVerifiedEmail($emails));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function userIds(): iterable
    {
        yield 'a string id' => ['42'];
        yield 'zero' => [0];
        yield 'no id' => [null];
    }

    #[DataProvider('userIds')]
    public function test_a_user_without_a_positive_numeric_id_is_refused(mixed $id): void
    {
        SsoProviderStub::gitHubAccount(['id' => $id], []);
        $this->expectExceptionMessage('GitHub returned no user id.');

        self::provider()->identify('code', 'verifier', 'nonce', self::REDIRECT_URI);
    }

    public function test_a_token_error_is_refused(): void
    {
        SsoProviderStub::failTokenRequestWith('bad_verification_code');
        $this->expectException(ProviderException::class);
        $this->expectExceptionMessage('https://github.com/login/oauth/access_token answered 200 bad_verification_code.');

        self::provider()->identify('code', 'verifier', 'nonce', self::REDIRECT_URI);
    }

    public function test_the_api_is_called_with_the_access_token_and_its_version(): void
    {
        SsoProviderStub::gitHubAccount(['id' => 42], []);

        self::assertSame('42', self::provider()->identify('code', 'verifier', 'nonce', self::REDIRECT_URI)->subject);
        self::assertSame(['X-GitHub-Api-Version' => '2022-11-28', 'User-Agent' => 'CWA-API-Components'], GitHubProvider::API_HEADERS);
    }

    private static function provider(): GitHubProvider
    {
        return new GitHubProvider(self::http(), 'client', 'secret');
    }
}
