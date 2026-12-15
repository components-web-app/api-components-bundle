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
use Silverback\ApiComponentsBundle\Entity\Sso\SsoAuthorizationRequest;
use Silverback\ApiComponentsBundle\Helper\Sso\Pkce;
use Silverback\ApiComponentsBundle\Helper\Sso\SsoRateLimiter;
use Silverback\ApiComponentsBundle\Helper\Sso\StateCookie;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\CookieTrait;

final class SsoStartTest extends FunctionalTestCase
{
    use CookieTrait;
    use SsoTrait;

    public function test_google_is_sent_the_code_flow_with_pkce_state_and_a_nonce(): void
    {
        $client = self::ssoClient();

        $query = self::start($client, 'google');

        self::assertStringStartsWith('https://accounts.google.com/o/oauth2/v2/auth?', self::location());
        self::assertSame(['response_type', 'client_id', 'redirect_uri', 'scope', 'state', 'code_challenge', 'code_challenge_method', 'nonce', 'prompt'], array_keys($query));
        self::assertSame('code', $query['response_type']);
        self::assertSame('google-client-id', $query['client_id']);
        self::assertSame('https://example.com/sso/google/callback', $query['redirect_uri']);
        self::assertSame('openid email', $query['scope']);
        self::assertSame('S256', $query['code_challenge_method']);
        self::assertMatchesRegularExpression('/\A[A-Za-z0-9_-]{43}\z/', $query['state']);
        self::assertMatchesRegularExpression('/\A[A-Za-z0-9_-]{43}\z/', $query['nonce']);
        self::assertMatchesRegularExpression('/\A[A-Za-z0-9_-]{43}\z/', $query['code_challenge']);
        self::assertSame('no-store, private', $client->getResponse()->getHeaders(false)['cache-control'][0] ?? null);
    }

    public function test_microsoft_is_sent_to_the_configured_tenant(): void
    {
        $query = self::start(self::ssoClient(), 'microsoft');

        self::assertStringStartsWith('https://login.microsoftonline.com/organizations/oauth2/v2.0/authorize?', self::location());
        self::assertSame('microsoft-client-id', $query['client_id']);
        self::assertSame('openid email profile', $query['scope']);
        self::assertSame('query', $query['response_mode']);
        self::assertSame('S256', $query['code_challenge_method']);
        self::assertArrayHasKey('nonce', $query);
    }

    public function test_github_is_sent_the_code_flow_with_pkce_and_no_nonce(): void
    {
        $query = self::start(self::ssoClient(), 'github');

        self::assertStringStartsWith('https://github.com/login/oauth/authorize?', self::location());
        self::assertSame('github-client-id', $query['client_id']);
        self::assertSame('read:user user:email', $query['scope']);
        self::assertSame('S256', $query['code_challenge_method']);
        self::assertSame('false', $query['allow_signup']);
        self::assertArrayNotHasKey('nonce', $query);
    }

    public function test_the_state_cookie_is_http_only_secure_lax_and_scoped_to_the_sso_paths(): void
    {
        $query = self::start(self::ssoClient(), 'google');

        $cookie = self::responseCookie(StateCookie::NAME);
        self::assertSame($query['state'], $cookie->getValue());
        self::assertSame('/sso/', $cookie->getPath());
        self::assertSame('lax', $cookie->getSameSite());
        self::assertTrue($cookie->isHttpOnly());
        self::assertTrue($cookie->isSecure());
        self::assertEqualsWithDelta(time() + 600, $cookie->getExpiresTime(), 5);
    }

    public function test_the_request_is_stored_hashed_with_its_verifier_encrypted(): void
    {
        $query = self::start(self::ssoClient(), 'google', '/admin/pages?tab=2');

        $requests = static::getEntityManager()->getRepository(SsoAuthorizationRequest::class)->findAll();
        self::assertCount(1, $requests);
        self::assertSame(hash('sha256', $query['state']), $requests[0]->stateHash);
        self::assertSame('google', $requests[0]->provider);
        self::assertSame(SsoAuthorizationRequest::SIGN_IN, $requests[0]->purpose);
        self::assertSame($query['nonce'], $requests[0]->nonce);
        self::assertSame('/admin/pages?tab=2', $requests[0]->redirectPath);
        self::assertNull($requests[0]->userId);
        self::assertNotSame($query['code_challenge'], $requests[0]->codeVerifier);
        self::assertNotSame($query['code_challenge'], Pkce::challenge($requests[0]->codeVerifier));
    }

    public function test_the_redirect_uri_never_comes_from_the_request(): void
    {
        $client = self::ssoClient();
        $client->request('GET', 'https://evil.example/sso/google/start', ['headers' => ['X-Forwarded-Host' => 'evil.example']]);

        self::assertSame('https://example.com/sso/google/callback', self::locationQuery()['redirect_uri']);
    }

    public function test_the_redirect_uri_follows_the_route_prefix(): void
    {
        static::bootKernel(['routePrefix' => '/_api']);
        $client = self::ssoClient();
        $client->request('GET', self::API . '/_api/sso/github/start');

        self::assertSame('https://example.com/_api/sso/github/callback', self::locationQuery()['redirect_uri']);
        self::assertSame('/_api/sso/', self::responseCookie(StateCookie::NAME)->getPath());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function redirects(): iterable
    {
        yield 'a plain path' => ['/admin', '/admin'];
        yield 'a path with a query' => ['/admin?tab=2', '/admin?tab=2'];
        yield 'a protocol-relative url' => ['//evil.example/x', '/'];
        yield 'a backslash' => ['/\evil.example', '/'];
        yield 'an absolute url' => ['https://evil.example/', '/'];
        yield 'a relative path' => ['admin', '/'];
        yield 'a fragment' => ['/admin#top', '/'];
        yield 'a newline' => ["/admin\nx", '/'];
    }

    #[DataProvider('redirects')]
    public function test_only_a_plain_internal_path_is_kept_as_the_redirect(string $redirect, string $kept): void
    {
        self::start(self::ssoClient(), 'google', $redirect);

        self::assertSame($kept, static::getEntityManager()->getRepository(SsoAuthorizationRequest::class)->findAll()[0]->redirectPath);
    }

    public function test_a_redirect_into_the_api_is_never_kept(): void
    {
        static::bootKernel(['routePrefix' => '/_api']);
        $client = self::ssoClient();
        $client->request('GET', self::API . '/_api/sso/google/start?redirect=' . rawurlencode('/_api/me'));

        self::assertSame('/', static::getEntityManager()->getRepository(SsoAuthorizationRequest::class)->findAll()[0]->redirectPath);
    }

    public function test_an_unknown_provider_is_not_found(): void
    {
        $client = self::ssoClient();
        $client->request('GET', self::API . '/sso/okta/start');

        self::assertResponseStatusCodeSame(404);
    }

    public function test_starts_are_limited_per_network(): void
    {
        $client = self::ssoClient();
        $counter = static::getContainer()->get('silverback.api_components.security.attempt_counter');
        $client->getKernelBrowser()->setServerParameter('REMOTE_ADDR', '2001:db8:aaaa:bbbb::1');
        for ($i = 0; $i < SsoRateLimiter::LIMIT; ++$i) {
            $counter->consume(SsoRateLimiter::KEY_PREFIX . '20010db8aaaabbbb', SsoRateLimiter::LIMIT, SsoRateLimiter::WINDOW_SECONDS);
        }
        static::rebootKernel();

        $client->request('GET', self::API . '/sso/google/start');

        self::assertLandedOnLogin(['sso_error' => 'too_many_requests']);
        self::assertResponseHasNoCookie(StateCookie::NAME);
        $client->getKernelBrowser()->setServerParameter('REMOTE_ADDR', '2001:db8:aaaa:cccc::1');
        self::start($client, 'google');
    }

    public function test_with_no_provider_enabled_only_the_empty_provider_list_is_routed(): void
    {
        static::bootKernel(['bundleConfig' => ['sso' => ['google' => ['enabled' => false], 'microsoft' => ['enabled' => false], 'github' => ['enabled' => false], 'oidc' => ['acme' => ['enabled' => false]]]]]);
        $client = self::ssoClient();

        $client->request('GET', self::API . '/sso/providers');
        self::assertResponseIsSuccessful();
        self::assertSame(['providers' => []], $client->getResponse()->toArray());

        $client->request('GET', self::API . '/sso/google/start');
        self::assertResponseStatusCodeSame(404);
    }
}
