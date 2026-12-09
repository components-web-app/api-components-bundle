<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Sso;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Security\Exception\AttemptLimitException;
use Silverback\ApiComponentsBundle\Sso\Action\IdentitiesAction;
use Silverback\ApiComponentsBundle\Sso\Action\ProvidersAction;
use Silverback\ApiComponentsBundle\Sso\Entity\SsoAuthorizationRequest;
use Silverback\ApiComponentsBundle\Sso\Entity\SsoIdentity;
use Silverback\ApiComponentsBundle\Sso\Pkce;
use Silverback\ApiComponentsBundle\Sso\SsoProviders;
use Silverback\ApiComponentsBundle\Sso\SsoRateLimiter;
use Silverback\ApiComponentsBundle\Sso\StateCookie;
use Silverback\ApiComponentsBundle\TwoFactor\TwoFactorResponses;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class SsoAccountFlowTest extends TestCase
{
    use SsoHarnessTrait;

    protected function setUp(): void
    {
        $this->setUpSso();
    }

    public function test_a_sign_in_starts_with_a_stored_request_and_the_state_cookie(): void
    {
        $response = $this->startAction()(Request::create(self::API . '/_api/sso/google/start', 'GET', ['redirect' => '/admin'], [], [], ['REMOTE_ADDR' => self::CLIENT_ADDRESS]), 'google');

        $query = self::queryOf((string) $response->headers->get('Location'));
        self::assertStringStartsWith('https://provider.example/authorize?', (string) $response->headers->get('Location'));
        self::assertSame('https://api.example.com/_api/sso/google/callback', $query['redirect_uri']);
        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
        $cookie = self::cookie($response, StateCookie::NAME);
        self::assertSame($query['state'], $cookie?->getValue());
        self::assertSame('/_api/sso/', $cookie->getPath());
        self::assertSame('example.com', $cookie->getDomain());
        self::assertSame(Cookie::SAMESITE_LAX, $cookie->getSameSite());
        self::assertTrue($cookie->isSecure());
        self::assertTrue($cookie->isHttpOnly());
        self::assertFalse($cookie->isRaw());
        self::assertSame($this->clock->now()->getTimestamp() + 600, $cookie->getExpiresTime());
        $stored = $this->entityManager->getRepository(SsoAuthorizationRequest::class)->findAll()[0];
        self::assertSame(['google', SsoAuthorizationRequest::SIGN_IN, '/admin', null, $query['nonce']], [$stored->provider, $stored->purpose, $stored->redirectPath, $stored->userId, $stored->nonce]);
        self::assertSame($this->clock->now()->getTimestamp() + 600, $stored->expiresAt->getTimestamp());
        $pending = $this->authorizationRequests->consume($query['state']);
        self::assertSame($query['code_challenge'], Pkce::challenge((string) $pending?->codeVerifier));
    }

    public function test_a_redirect_into_the_api_or_off_the_site_becomes_the_default(): void
    {
        foreach (['/_api/me', '//evil.example', null, ['/admin']] as $redirect) {
            $this->startAction()(Request::create(self::API . '/_api/sso/google/start', 'GET', null === $redirect ? [] : ['redirect' => $redirect]), 'google');
        }

        self::assertSame(['/', '/', '/', '/'], array_map(static fn (SsoAuthorizationRequest $request): string => $request->redirectPath, $this->entityManager->getRepository(SsoAuthorizationRequest::class)->findAll()));
    }

    public function test_a_start_for_an_unknown_provider_is_not_found(): void
    {
        $this->expectException(NotFoundHttpException::class);

        $this->startAction()(Request::create(self::API . '/_api/sso/okta/start'), 'okta');
    }

    public function test_starts_are_limited_per_network(): void
    {
        $this->exhaustLimit();

        $response = $this->startAction()(Request::create(self::API . '/_api/sso/google/start', 'GET', [], [], [], ['REMOTE_ADDR' => self::CLIENT_ADDRESS]), 'google');

        self::assertSame('https://app.example.com/login?sso_error=too_many_requests', $response->headers->get('Location'));
        self::assertNull(self::cookie($response, StateCookie::NAME));
        self::assertSame(0, $this->entityManager->getRepository(SsoAuthorizationRequest::class)->count([]));
    }

    public function test_a_signed_in_user_starts_a_link_with_their_password(): void
    {
        $user = $this->persistUser();
        $this->signInWithSession($user);

        $response = $this->startAction()->link(self::jsonRequest(['password' => 'password', 'redirect' => '/account']), 'github');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
        $body = self::body($response);
        self::assertSame(['authorizationUrl'], array_keys($body));
        self::assertSame(self::queryOf($body['authorizationUrl'])['state'], self::cookie($response, StateCookie::NAME)?->getValue());
        $stored = $this->entityManager->getRepository(SsoAuthorizationRequest::class)->findAll()[0];
        self::assertSame(['github', SsoAuthorizationRequest::LINK, '/account', (string) $user->getId()], [$stored->provider, $stored->purpose, $stored->redirectPath, $stored->userId]);
    }

    public function test_a_link_for_an_unknown_provider_is_not_found(): void
    {
        $response = $this->startAction()->link(self::jsonRequest([]), 'okta');

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('application/problem+json', $response->headers->get('Content-Type'));
        self::assertSame(['title' => 'An error occurred', 'status' => 404, 'detail' => 'This sign-in provider is not available.'], self::body($response));
    }

    public function test_a_link_needs_a_signed_in_user(): void
    {
        $response = $this->startAction()->link(self::jsonRequest(['password' => 'password']), 'google');

        self::assertSame(401, $response->getStatusCode());
        self::assertSame('Sign in to link an account.', self::body($response)['detail']);
    }

    public function test_links_are_limited_per_network(): void
    {
        $this->signInWithSession($this->persistUser());
        $this->exhaustLimit();

        try {
            $this->startAction()->link(self::jsonRequest(['password' => 'password']), 'google');
            self::fail('The link was not limited.');
        } catch (AttemptLimitException $exception) {
            self::assertSame([AttemptLimitException::TOO_MANY_REQUESTS, 'Too many requests. Try again shortly.', ['Retry-After' => SsoRateLimiter::WINDOW_SECONDS], null], [$exception->reason, $exception->getMessage(), $exception->getHeaders(), $exception->until]);
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function passwords(): iterable
    {
        yield 'no password' => [[], 'Enter your current password.'];
        yield 'an empty password' => [['password' => ''], 'Enter your current password.'];
        yield 'a password that is not a string' => [['password' => 1], 'Enter your current password.'];
        yield 'a wrong password' => [['password' => 'wrong'], 'The password is not correct.'];
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('passwords')]
    public function test_a_link_needs_the_current_password(array $body, string $message): void
    {
        $this->signInWithSession($this->persistUser());

        $response = $this->startAction()->link(self::jsonRequest($body), 'google');

        self::assertSame(422, $response->getStatusCode());
        self::assertSame([['propertyPath' => 'password', 'message' => $message]], array_map(static fn (array $violation): array => array_intersect_key($violation, ['propertyPath' => true, 'message' => true]), self::body($response)['violations']));
        self::assertSame(0, $this->entityManager->getRepository(SsoAuthorizationRequest::class)->count([]));
    }

    public function test_an_sso_only_user_links_without_a_password(): void
    {
        $user = $this->persistUser()->setSsoOnly(true);
        $this->signInWithSession($user);

        self::assertSame(200, $this->startAction()->link(self::jsonRequest([]), 'google')->getStatusCode());
    }

    public function test_a_link_needs_a_second_factor_when_the_user_has_one(): void
    {
        [$user, $secret] = $this->enrolledUser();
        $this->signInWithSession($user);

        $refused = $this->startAction()->link(self::jsonRequest(['password' => 'password']), 'google');
        self::assertSame(422, $refused->getStatusCode());
        self::assertSame(TwoFactorResponses::CODE_PROPERTY, self::body($refused)['violations'][0]['propertyPath']);

        $response = $this->startAction()->link(self::jsonRequest(['password' => 'password', TwoFactorResponses::CODE_PROPERTY => $this->code($secret)]), 'google');
        self::assertSame(200, $response->getStatusCode());
    }

    public function test_a_second_account_of_one_provider_is_refused(): void
    {
        $user = $this->persistUser();
        $this->link($user);
        $this->signInWithSession($user);

        $response = $this->startAction()->link(self::jsonRequest(['password' => 'password']), 'google');

        self::assertSame(422, $response->getStatusCode());
        self::assertSame(['provider', 'A Google account is already linked. Remove it before linking another.'], [self::body($response)['violations'][0]['propertyPath'], self::body($response)['violations'][0]['message']]);
    }

    public function test_the_linked_accounts_are_listed(): void
    {
        $user = $this->persistUser();
        $other = $this->persistUser('other');
        $this->link($other, 'github', '9');
        $google = $this->link($user);
        $google->emailAddress = 'me@gmail.com';
        $this->clock->sleep(60);
        $google->lastUsedAt = $this->clock->now();
        $this->link($user, 'github', '42');
        $this->entityManager->flush();
        $this->signInWithSession($user);

        $response = $this->identitiesAction()->list();

        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
        $linkedAt = $google->createdAt->format(\DATE_ATOM);
        self::assertSame(['identities' => [
            ['provider' => 'github', 'name' => 'GitHub', 'email' => null, 'linkedAt' => $this->clock->now()->format(\DATE_ATOM), 'lastUsedAt' => null],
            ['provider' => 'google', 'name' => 'Google', 'email' => 'me@gmail.com', 'linkedAt' => $linkedAt, 'lastUsedAt' => $this->clock->now()->format(\DATE_ATOM)],
        ]], self::body($response));
    }

    public function test_listing_needs_a_signed_in_user(): void
    {
        self::assertSame(401, $this->identitiesAction()->list()->getStatusCode());
        self::assertSame('Sign in to see your linked accounts.', self::body($this->identitiesAction()->list())['detail']);
    }

    public function test_an_account_is_unlinked_and_the_user_told(): void
    {
        $user = $this->persistUser();
        $this->link($user)->emailAddress = 'me@gmail.com';
        $this->entityManager->flush();
        $this->signInWithSession($user);
        $this->expectMailer()->expects(self::once())->method('sendSsoAccountUnlinkedEmail')->with($user, 'Google', 'me@gmail.com');

        $response = $this->identitiesAction()->unlink('google');

        self::assertSame(204, $response->getStatusCode());
        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
        $this->entityManager->clear();
        self::assertSame(0, $this->entityManager->getRepository(SsoIdentity::class)->count([]));
        self::assertSame([['notice', 'A google account was unlinked from user.']], $this->logs);
    }

    public function test_unlinking_needs_a_signed_in_user(): void
    {
        $response = $this->identitiesAction()->unlink('google');

        self::assertSame(401, $response->getStatusCode());
        self::assertSame('Sign in to remove a linked account.', self::body($response)['detail']);
    }

    public function test_unlinking_an_account_that_is_not_linked_is_not_found(): void
    {
        $user = $this->persistUser();
        $this->link($this->persistUser('other'));
        $this->signInWithSession($user);

        $response = $this->identitiesAction()->unlink('google');

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
        self::assertSame(1, $this->entityManager->getRepository(SsoIdentity::class)->count([]));
    }

    /**
     * @return iterable<string, array{bool, string, list<string>, bool}>
     */
    public static function waysToSignIn(): iterable
    {
        yield 'a password' => [false, 'hash', [], true];
        yield 'sso only' => [true, 'hash', [], false];
        yield 'an empty password' => [false, '', [], false];
        yield 'sso only with another account' => [true, 'hash', ['github'], true];
    }

    /**
     * @param list<string> $others
     */
    #[DataProvider('waysToSignIn')]
    public function test_the_last_way_to_sign_in_is_never_unlinked(bool $isSsoOnly, string $password, array $others, bool $isUnlinked): void
    {
        $user = $this->persistUser()->setSsoOnly($isSsoOnly)->setPassword($password);
        $this->link($user);
        foreach ($others as $provider) {
            $this->link($user, $provider, 'other');
        }
        $this->signInWithSession($user);

        $response = $this->identitiesAction()->unlink('google');

        if ($isUnlinked) {
            self::assertSame(204, $response->getStatusCode());

            return;
        }
        self::assertSame(422, $response->getStatusCode());
        self::assertSame(['propertyPath' => 'provider', 'message' => 'This is the only way left to sign in to your account, so it cannot be removed.', 'code' => IdentitiesAction::LAST_WAY_CODE], array_intersect_key(self::body($response)['violations'][0], ['propertyPath' => true, 'message' => true, 'code' => true]));
        self::assertSame(1 + \count($others), $this->entityManager->getRepository(SsoIdentity::class)->count([]));
    }

    public function test_the_enabled_providers_are_listed_with_their_start_urls(): void
    {
        $response = (new ProvidersAction(new SsoProviders([new FakeSsoProvider('github'), new FakeSsoProvider('google')]), $this->urls))();

        self::assertSame(['providers' => [
            ['id' => 'google', 'name' => 'Google', 'preset' => 'google', 'startUrl' => 'https://api.example.com/_api/sso/google/start'],
            ['id' => 'github', 'name' => 'GitHub', 'preset' => 'github', 'startUrl' => 'https://api.example.com/_api/sso/github/start'],
        ]], self::body($response));
        self::assertSame('max-age=300, public, s-maxage=300', $response->headers->get('Cache-Control'));
    }

    private function exhaustLimit(): void
    {
        for ($i = 0; $i < SsoRateLimiter::LIMIT; ++$i) {
            $this->attempts->consume(SsoRateLimiter::KEY_PREFIX . 'c0000201', SsoRateLimiter::LIMIT, SsoRateLimiter::WINDOW_SECONDS);
        }
    }
}
