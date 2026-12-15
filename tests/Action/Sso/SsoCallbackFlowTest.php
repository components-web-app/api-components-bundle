<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Action\Sso;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Entity\Sso\SsoAuthorizationRequest;
use Silverback\ApiComponentsBundle\Entity\Sso\SsoIdentity;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Helper\Sso\Provider\ProviderIdentity;
use Silverback\ApiComponentsBundle\Helper\Sso\SsoProof;
use Silverback\ApiComponentsBundle\Helper\Sso\SsoRateLimiter;
use Silverback\ApiComponentsBundle\Helper\Sso\StateCookie;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorCookies;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\Tests\Helper\Sso\SsoHarnessTrait;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class SsoCallbackFlowTest extends TestCase
{
    use SsoHarnessTrait;

    protected function setUp(): void
    {
        $this->setUpSso();
    }

    public function test_a_linked_account_signs_in_and_lands_on_its_redirect_path(): void
    {
        $user = $this->persistUser();
        $this->link($user);
        $this->provider->identity = new ProviderIdentity('subject', 'new@example.com', null, false);
        $state = $this->start(SsoAuthorizationRequest::SIGN_IN, '/admin?tab=2');

        $response = $this->returnFrom(['code' => 'code', 'state' => $state], $state);

        self::assertSame('https://app.example.com/admin?tab=2', $response->headers->get('Location'));
        self::assertSame(302, $response->getStatusCode());
        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
        self::assertSame('no-referrer', $response->headers->get('Referrer-Policy'));
        self::assertNotNull(self::cookie($response, 'api_components'));
        self::assertSame(1, self::cookie($response, StateCookie::NAME)?->getExpiresTime());
        self::assertNull($this->tokenStorage->getToken());
        [$code, $verifier, $nonce, $redirectUri] = $this->provider->identified[0];
        self::assertSame('code', $code);
        self::assertMatchesRegularExpression('/\A[A-Za-z0-9_-]{43}\z/', $verifier);
        self::assertMatchesRegularExpression('/\A[A-Za-z0-9_-]{43}\z/', $nonce);
        self::assertSame('https://api.example.com/_api/sso/google/callback', $redirectUri);
        $this->entityManager->clear();
        $identity = $this->entityManager->getRepository(SsoIdentity::class)->findAll()[0];
        self::assertSame('new@example.com', $identity->emailAddress);
        self::assertSame($this->clock->now()->getTimestamp(), $identity->lastUsedAt?->getTimestamp());
        self::assertSame([], $this->logs);
    }

    public function test_the_signed_in_token_is_given_to_the_success_handler_and_restored_afterwards(): void
    {
        $user = $this->persistUser();
        $this->link($user);
        $this->signInWithSession($this->persistUser('other'));
        $previous = $this->tokenStorage->getToken();
        $this->provider->identity = new ProviderIdentity('subject', null, null, false);
        $state = $this->start(SsoAuthorizationRequest::SIGN_IN);

        $this->returnFrom(['code' => 'code', 'state' => $state], $state);

        self::assertSame($previous, $this->tokenStorage->getToken());
    }

    public function test_an_unknown_provider_is_not_found(): void
    {
        $this->expectException(NotFoundHttpException::class);

        $this->callbackAction()($this->callbackRequest([]), 'okta');
    }

    /**
     * @return iterable<string, array{?string, ?string}>
     */
    public static function badStates(): iterable
    {
        yield 'no cookie' => [null, 'state'];
        yield 'no query state' => ['state', null];
        yield 'an empty cookie' => ['', ''];
        yield 'a different cookie' => ['other', 'state'];
    }

    #[DataProvider('badStates')]
    public function test_a_state_that_is_not_the_cookie_is_refused(?string $cookie, ?string $query): void
    {
        $this->persistUser();
        $state = $this->start(SsoAuthorizationRequest::SIGN_IN);

        $response = $this->returnFrom(null === $query ? ['code' => 'code'] : ['code' => 'code', 'state' => 'state' === $query ? $state : $query], 'state' === $cookie ? $state : $cookie);

        self::assertSame('https://app.example.com/login?sso_error=invalid_state', $response->headers->get('Location'));
        self::assertSame([], $this->provider->identified);
    }

    public function test_a_state_is_consumed_once(): void
    {
        $this->link($this->persistUser());
        $this->provider->identity = new ProviderIdentity('subject', null, null, false);
        $state = $this->start(SsoAuthorizationRequest::SIGN_IN);
        $this->returnFrom(['code' => 'code', 'state' => $state], $state);

        $response = $this->returnFrom(['code' => 'code', 'state' => $state], $state);

        self::assertSame('https://app.example.com/login?sso_error=invalid_state', $response->headers->get('Location'));
    }

    public function test_a_state_expires_after_ten_minutes(): void
    {
        $this->link($this->persistUser());
        $this->provider->identity = new ProviderIdentity('subject', null, null, false);
        $state = $this->start(SsoAuthorizationRequest::SIGN_IN);
        $this->clock->sleep(599);
        $this->entityManager->clear();
        $fresh = $this->start(SsoAuthorizationRequest::SIGN_IN);
        self::assertSame('https://app.example.com/', $this->returnFrom(['code' => 'code', 'state' => $fresh], $fresh)->headers->get('Location'));

        $this->clock->sleep(1);

        self::assertSame('https://app.example.com/login?sso_error=invalid_state', $this->returnFrom(['code' => 'code', 'state' => $state], $state)->headers->get('Location'));
    }

    public function test_starting_removes_expired_requests_only(): void
    {
        $this->start(SsoAuthorizationRequest::SIGN_IN);
        $this->clock->sleep(300);
        $this->start(SsoAuthorizationRequest::SIGN_IN);
        $this->clock->sleep(300);

        $this->start(SsoAuthorizationRequest::SIGN_IN);

        self::assertSame(2, $this->entityManager->getRepository(SsoAuthorizationRequest::class)->count([]));
    }

    public function test_a_state_started_for_another_provider_is_refused(): void
    {
        $started = $this->authorizationRequests->start('github', SsoAuthorizationRequest::SIGN_IN, '/');

        $response = $this->returnFrom(['code' => 'code', 'state' => $started['state']], $started['state']);

        self::assertSame('https://app.example.com/login?sso_error=invalid_state', $response->headers->get('Location'));
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, string}>
     */
    public static function failures(): iterable
    {
        yield 'a cancelled sign-in' => [SsoAuthorizationRequest::SIGN_IN, ['error' => 'access_denied'], 'https://app.example.com/login?sso_error=cancelled'];
        yield 'a provider error on sign-in' => [SsoAuthorizationRequest::SIGN_IN, ['error' => 'server_error'], 'https://app.example.com/login?sso_error=provider_error'];
        yield 'no code on sign-in' => [SsoAuthorizationRequest::SIGN_IN, [], 'https://app.example.com/login?sso_error=provider_error'];
        yield 'an empty code on sign-in' => [SsoAuthorizationRequest::SIGN_IN, ['code' => ''], 'https://app.example.com/login?sso_error=provider_error'];
        yield 'a code that is a list' => [SsoAuthorizationRequest::SIGN_IN, ['code' => ['a']], 'https://app.example.com/login?sso_error=provider_error'];
        yield 'an error that is a list' => [SsoAuthorizationRequest::SIGN_IN, ['code' => 'code', 'error' => ['access_denied']], 'https://app.example.com/login?sso_error=provider_error'];
        yield 'a cancelled link' => [SsoAuthorizationRequest::LINK, ['error' => 'access_denied'], 'https://app.example.com/account?tab=1&sso_error=cancelled'];
        yield 'a provider error on a link' => [SsoAuthorizationRequest::LINK, ['error' => 'temporarily_unavailable'], 'https://app.example.com/account?tab=1&sso_error=provider_error'];
    }

    /**
     * @param array<string, mixed> $query
     */
    #[DataProvider('failures')]
    public function test_a_provider_that_answers_no_code_lands_with_an_error(string $purpose, array $query, string $location): void
    {
        $user = $this->persistUser();
        $state = $this->start($purpose, '/account?tab=1', $user);

        $response = $this->returnFrom($query + ['state' => $state], $state);

        self::assertSame($location, $response->headers->get('Location'));
        self::assertSame([], $this->provider->identified);
    }

    public function test_a_code_the_provider_refuses_is_logged_and_lands_as_a_provider_error(): void
    {
        $state = $this->start(SsoAuthorizationRequest::SIGN_IN);

        $response = $this->returnFrom(['code' => 'code', 'state' => $state], $state);

        self::assertSame('https://app.example.com/login?sso_error=provider_error', $response->headers->get('Location'));
        self::assertSame([['warning', 'A google sign-in failed: The provider refused the code.']], $this->logs);
    }

    public function test_callbacks_are_limited_per_network(): void
    {
        for ($i = 0; $i < SsoRateLimiter::LIMIT; ++$i) {
            $this->attempts->consume(SsoRateLimiter::KEY_PREFIX . 'c0000201', SsoRateLimiter::LIMIT, SsoRateLimiter::WINDOW_SECONDS);
        }
        $state = $this->start(SsoAuthorizationRequest::SIGN_IN);

        $response = $this->returnFrom(['code' => 'code', 'state' => $state], $state);

        self::assertSame('https://app.example.com/login?sso_error=too_many_requests', $response->headers->get('Location'));
        self::assertSame(1, self::cookie($response, StateCookie::NAME)?->getExpiresTime());
        self::assertSame(0, $this->entityManager->getRepository(SsoAuthorizationRequest::class)->count([]));
        self::assertSame([], $this->provider->identified);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function purposesLandingOnTheirRedirect(): iterable
    {
        yield 'a link' => [SsoAuthorizationRequest::LINK, 'https://app.example.com/account?tab=1&sso_error='];
        yield 'a reauthentication' => [SsoAuthorizationRequest::REAUTHENTICATE, 'https://app.example.com/account?tab=1&sso_error='];
        yield 'a sign-in' => [SsoAuthorizationRequest::SIGN_IN, 'https://app.example.com/login?sso_error='];
    }

    #[DataProvider('purposesLandingOnTheirRedirect')]
    public function test_a_limited_callback_lands_where_its_request_started(string $purpose, string $landing): void
    {
        for ($i = 0; $i < SsoRateLimiter::LIMIT; ++$i) {
            $this->attempts->consume(SsoRateLimiter::KEY_PREFIX . 'c0000201', SsoRateLimiter::LIMIT, SsoRateLimiter::WINDOW_SECONDS);
        }
        $state = $this->start($purpose, '/account?tab=1', $this->persistUser());

        $response = $this->returnFrom(['code' => 'code', 'state' => $state], $state);

        self::assertSame($landing . 'too_many_requests', $response->headers->get('Location'));
    }

    #[DataProvider('purposesLandingOnTheirRedirect')]
    public function test_an_expired_state_lands_where_its_request_started(string $purpose, string $landing): void
    {
        $state = $this->start($purpose, '/account?tab=1', $this->persistUser());
        $this->clock->sleep(600);

        $response = $this->returnFrom(['code' => 'code', 'state' => $state], $state);

        self::assertSame($landing . 'invalid_state', $response->headers->get('Location'));
        self::assertSame([], $this->provider->identified);
    }

    #[DataProvider('purposesLandingOnTheirRedirect')]
    public function test_a_state_started_for_another_provider_lands_where_its_request_started(string $purpose, string $landing): void
    {
        $started = $this->authorizationRequests->start('github', $purpose, '/account?tab=1', $this->persistUser());

        $response = $this->returnFrom(['code' => 'code', 'state' => $started['state']], $started['state']);

        self::assertSame($landing . 'invalid_state', $response->headers->get('Location'));
    }

    public function test_an_unknown_account_is_refused_and_nothing_is_created(): void
    {
        $this->provider->identity = new ProviderIdentity('subject', 'user@example.com', 'user@example.com', false);
        $this->persistUser();
        $state = $this->start(SsoAuthorizationRequest::SIGN_IN);

        $response = $this->returnFrom(['code' => 'code', 'state' => $state], $state);

        self::assertSame('https://app.example.com/login?sso_error=unknown_account', $response->headers->get('Location'));
        self::assertNull(self::cookie($response, 'api_components'));
        self::assertSame(0, $this->entityManager->getRepository(SsoIdentity::class)->count([]));
    }

    public function test_a_vouched_email_of_a_user_with_that_verified_email_links_them(): void
    {
        $user = $this->persistUser();
        $this->provider->identity = new ProviderIdentity('subject', 'User@Example.com', 'User@Example.com', true);
        $this->expectMailer()->expects(self::once())->method('sendSsoAccountLinkedEmail')->with($user, 'Google', 'User@Example.com');
        $state = $this->start(SsoAuthorizationRequest::SIGN_IN);

        $response = $this->returnFrom(['code' => 'code', 'state' => $state], $state);

        self::assertSame('https://app.example.com/', $response->headers->get('Location'));
        self::assertNotNull(self::cookie($response, 'api_components'));
        $this->entityManager->clear();
        $identity = $this->entityManager->getRepository(SsoIdentity::class)->findAll()[0];
        self::assertSame(['google', 'subject', 'User@Example.com', true], [$identity->provider, $identity->subject, $identity->emailAddress, $identity->autoLinked]);
        self::assertSame([['notice', 'A google account was linked to user.']], $this->logs);
    }

    /**
     * @return iterable<string, array{list<string>, bool, string}>
     */
    public static function candidates(): iterable
    {
        yield 'a CMS admin' => [['ROLE_CMS_ADMIN'], true, 'link_required'];
        yield 'a user admin' => [['ROLE_USER_ADMIN'], true, 'link_required'];
        yield 'a super admin' => [['ROLE_SUPER_ADMIN'], true, 'link_required'];
        yield 'a disabled user' => [['ROLE_USER'], false, 'account_disabled'];
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('candidates')]
    public function test_an_admin_or_a_disabled_user_is_never_linked_by_email(array $roles, bool $isEnabled, string $error): void
    {
        $user = $this->persistUser();
        $user->setRoles($roles)->setEnabled($isEnabled);
        $this->entityManager->flush();
        $this->provider->identity = new ProviderIdentity('subject', 'user@example.com', 'user@example.com', true);
        $this->expectMailer()->expects(self::never())->method('sendSsoAccountLinkedEmail');
        $state = $this->start(SsoAuthorizationRequest::SIGN_IN);

        $response = $this->returnFrom(['code' => 'code', 'state' => $state], $state);

        self::assertSame('https://app.example.com/login?sso_error=' . $error, $response->headers->get('Location'));
        self::assertSame(0, $this->entityManager->getRepository(SsoIdentity::class)->count([]));
    }

    /**
     * @return iterable<string, array{ProviderIdentity, bool}>
     */
    public static function noLinks(): iterable
    {
        yield 'auto-link not allowed' => [new ProviderIdentity('subject', 'user@example.com', 'user@example.com', false), true];
        yield 'no verified email' => [new ProviderIdentity('subject', 'user@example.com', null, true), true];
        yield 'another email' => [new ProviderIdentity('subject', 'other@example.com', 'other@example.com', true), true];
        yield 'a user whose email is not verified' => [new ProviderIdentity('subject', 'user@example.com', 'user@example.com', true), false];
    }

    #[DataProvider('noLinks')]
    public function test_nothing_links_without_a_vouched_match_for_a_verified_email(ProviderIdentity $identity, bool $isUserVerified): void
    {
        $this->persistUser()->setEmailAddressVerified($isUserVerified);
        $this->entityManager->flush();
        $this->provider->identity = $identity;
        $state = $this->start(SsoAuthorizationRequest::SIGN_IN);

        $response = $this->returnFrom(['code' => 'code', 'state' => $state], $state);

        self::assertSame('https://app.example.com/login?sso_error=unknown_account', $response->headers->get('Location'));
    }

    public function test_an_email_two_users_share_links_nobody(): void
    {
        $this->persistUser('a');
        $this->persistUser('b')->setEmailAddress('A@example.com');
        $this->entityManager->flush();
        $this->provider->identity = new ProviderIdentity('subject', 'a@example.com', 'a@example.com', true);
        $state = $this->start(SsoAuthorizationRequest::SIGN_IN);

        $response = $this->returnFrom(['code' => 'code', 'state' => $state], $state);

        self::assertSame('https://app.example.com/login?sso_error=unknown_account', $response->headers->get('Location'));
    }

    public function test_a_candidate_already_linked_to_another_account_of_the_provider_is_not_relinked(): void
    {
        $user = $this->persistUser();
        $this->link($user, 'google', 'another-subject');
        $this->provider->identity = new ProviderIdentity('subject', 'user@example.com', 'user@example.com', true);
        $state = $this->start(SsoAuthorizationRequest::SIGN_IN);

        $response = $this->returnFrom(['code' => 'code', 'state' => $state], $state);

        self::assertSame('https://app.example.com/login?sso_error=unknown_account', $response->headers->get('Location'));
        self::assertSame(1, $this->entityManager->getRepository(SsoIdentity::class)->count([]));
    }

    /**
     * @return iterable<string, array{bool, bool, ?string, string}>
     */
    public static function accountStates(): iterable
    {
        yield 'disabled' => [false, true, null, 'https://app.example.com/login?sso_error=account_disabled'];
        yield 'unverified' => [true, false, null, 'https://app.example.com/login?sso_error=email_not_verified'];
        yield 'unverified, with the vouched email' => [true, false, 'user@example.com', 'https://app.example.com/'];
        yield 'unverified, with another vouched email' => [true, false, 'other@example.com', 'https://app.example.com/login?sso_error=email_not_verified'];
    }

    #[DataProvider('accountStates')]
    public function test_a_linked_user_must_be_able_to_sign_in(bool $isEnabled, bool $isVerified, ?string $verifiedEmail, string $location): void
    {
        $user = $this->persistUser();
        $user->setEnabled($isEnabled)->setEmailAddressVerified($isVerified);
        $this->link($user);
        $this->provider->identity = new ProviderIdentity('subject', $verifiedEmail, $verifiedEmail, false);
        $state = $this->start(SsoAuthorizationRequest::SIGN_IN);

        $response = $this->returnFrom(['code' => 'code', 'state' => $state], $state);

        self::assertSame($location, $response->headers->get('Location'));
        self::assertSame('https://app.example.com/' === $location, null !== self::cookie($response, 'api_components'));
    }

    public function test_a_user_with_two_factor_is_sent_to_the_challenge(): void
    {
        [$user] = $this->enrolledUser();
        $this->link($user);
        $this->provider->identity = new ProviderIdentity('subject', null, null, false);
        $state = $this->start(SsoAuthorizationRequest::SIGN_IN, '/admin?x=1');

        $response = $this->returnFrom(['code' => 'code', 'state' => $state], $state);

        self::assertSame('https://app.example.com/login?two_factor=1&two_factor_methods=totp%2Crecovery&trusted_device_days=30&redirect=%2Fadmin%3Fx%3D1', $response->headers->get('Location'));
        self::assertNull(self::cookie($response, 'api_components'));
        self::assertNotNull(self::cookie($response, TwoFactorCookies::CHALLENGE));
    }

    public function test_the_challenge_landing_offers_no_trusted_browser_when_none_may_be_trusted(): void
    {
        $this->setUpSso(trustedDevices: false);
        [$user] = $this->enrolledUser();
        $this->link($user);
        $this->provider->identity = new ProviderIdentity('subject', null, null, false);
        $state = $this->start(SsoAuthorizationRequest::SIGN_IN);

        $response = $this->returnFrom(['code' => 'code', 'state' => $state], $state);

        self::assertSame('https://app.example.com/login?two_factor=1&two_factor_methods=totp%2Crecovery&redirect=%2F', $response->headers->get('Location'));
    }

    public function test_a_user_who_must_enrol_is_sent_to_enrol(): void
    {
        $this->setUpSso(['ROLE_USER']);
        $this->link($this->persistUser());
        $this->provider->identity = new ProviderIdentity('subject', null, null, false);
        $state = $this->start(SsoAuthorizationRequest::SIGN_IN);

        $response = $this->returnFrom(['code' => 'code', 'state' => $state], $state);

        self::assertSame('https://app.example.com/login?two_factor_enrolment=1&redirect=%2F', $response->headers->get('Location'));
        self::assertNotNull(self::cookie($response, TwoFactorCookies::ENROLMENT));
    }

    public function test_a_link_adds_the_account_to_the_user_who_started_it(): void
    {
        $user = $this->persistUser();
        $this->provider->identity = new ProviderIdentity('subject', 'me@gmail.com', 'me@gmail.com', false);
        $this->expectMailer()->expects(self::once())->method('sendSsoAccountLinkedEmail')->with($user, 'Google', 'me@gmail.com');
        $state = $this->start(SsoAuthorizationRequest::LINK, '/account', $user);

        $response = $this->returnFrom(['code' => 'code', 'state' => $state], $state);

        self::assertSame('https://app.example.com/account?sso_linked=google', $response->headers->get('Location'));
        self::assertNull(self::cookie($response, 'api_components'));
        self::assertSame([false], array_map(static fn (SsoIdentity $identity): bool => $identity->autoLinked, $this->entityManager->getRepository(SsoIdentity::class)->findAll()));
    }

    public function test_a_user_who_reaches_an_admin_role_after_an_auto_link_must_link_the_account_again_while_signed_in(): void
    {
        $user = $this->persistUser()->setRoles(['ROLE_CMS_ADMIN']);
        $this->link($user)->autoLinked = true;
        $this->entityManager->flush();
        $this->provider->identity = new ProviderIdentity('subject', null, null, false);

        $signIn = $this->start(SsoAuthorizationRequest::SIGN_IN);
        $refused = $this->returnFrom(['code' => 'code', 'state' => $signIn], $signIn);
        $link = $this->start(SsoAuthorizationRequest::LINK, '/account', $user);
        $relinked = $this->returnFrom(['code' => 'code', 'state' => $link], $link);
        $signIn = $this->start(SsoAuthorizationRequest::SIGN_IN);
        $signedIn = $this->returnFrom(['code' => 'code', 'state' => $signIn], $signIn);

        self::assertSame('https://app.example.com/login?sso_error=link_required', $refused->headers->get('Location'));
        self::assertNull(self::cookie($refused, 'api_components'));
        self::assertSame('https://app.example.com/account?sso_linked=google', $relinked->headers->get('Location'));
        self::assertSame('https://app.example.com/', $signedIn->headers->get('Location'));
        $this->entityManager->clear();
        self::assertFalse($this->entityManager->getRepository(SsoIdentity::class)->findAll()[0]->autoLinked);
    }

    public function test_an_auto_linked_user_who_reaches_no_admin_role_keeps_signing_in(): void
    {
        $user = $this->persistUser();
        $this->link($user)->autoLinked = true;
        $this->entityManager->flush();
        $this->provider->identity = new ProviderIdentity('subject', null, null, false);
        $state = $this->start(SsoAuthorizationRequest::SIGN_IN);

        $response = $this->returnFrom(['code' => 'code', 'state' => $state], $state);

        self::assertSame('https://app.example.com/', $response->headers->get('Location'));
    }

    public function test_linking_another_account_of_the_provider_never_replaces_an_auto_linked_one(): void
    {
        $user = $this->persistUser();
        $this->link($user)->autoLinked = true;
        $this->entityManager->flush();
        $this->provider->identity = new ProviderIdentity('another-subject', null, null, false);
        $state = $this->start(SsoAuthorizationRequest::LINK, '/account', $user);

        $response = $this->returnFrom(['code' => 'code', 'state' => $state], $state);

        self::assertSame('https://app.example.com/account?sso_error=already_linked', $response->headers->get('Location'));
        $this->entityManager->clear();
        self::assertSame([['subject', true]], array_map(static fn (SsoIdentity $identity): array => [$identity->subject, $identity->autoLinked], $this->entityManager->getRepository(SsoIdentity::class)->findAll()));
    }

    public function test_a_link_to_an_account_already_linked_to_the_same_user_sends_no_email(): void
    {
        $user = $this->persistUser();
        $this->link($user);
        $this->provider->identity = new ProviderIdentity('subject', null, null, false);
        $this->expectMailer()->expects(self::never())->method('sendSsoAccountLinkedEmail');
        $state = $this->start(SsoAuthorizationRequest::LINK, '/account', $user);

        $response = $this->returnFrom(['code' => 'code', 'state' => $state], $state);

        self::assertSame('https://app.example.com/account?sso_linked=google', $response->headers->get('Location'));
    }

    public function test_a_link_to_an_account_of_another_user_is_refused(): void
    {
        $this->link($this->persistUser('other'));
        $user = $this->persistUser();
        $this->provider->identity = new ProviderIdentity('subject', null, null, false);
        $this->expectMailer()->expects(self::never())->method('sendSsoAccountLinkedEmail');
        $state = $this->start(SsoAuthorizationRequest::LINK, '/account', $user);

        $response = $this->returnFrom(['code' => 'code', 'state' => $state], $state);

        self::assertSame('https://app.example.com/account?sso_error=already_linked', $response->headers->get('Location'));
    }

    public function test_a_link_for_a_user_who_has_gone_is_refused(): void
    {
        $user = $this->persistUser();
        $state = $this->start(SsoAuthorizationRequest::LINK, '/account', $user);
        $this->entityManager->remove($user);
        $this->entityManager->flush();
        $this->provider->identity = new ProviderIdentity('subject', null, null, false);

        $response = $this->returnFrom(['code' => 'code', 'state' => $state], $state);

        self::assertSame('https://app.example.com/account?sso_error=invalid_state', $response->headers->get('Location'));
    }

    public function test_a_link_verifies_the_users_email_when_the_provider_vouches_for_it(): void
    {
        $user = $this->persistUser()->setEmailAddressVerified(false);
        $this->provider->identity = new ProviderIdentity('subject', 'user@example.com', ' USER@example.com ', false);
        $state = $this->start(SsoAuthorizationRequest::LINK, '/account', $user);

        $this->returnFrom(['code' => 'code', 'state' => $state], $state);

        self::assertTrue($user->isEmailAddressVerified());
    }

    public function test_a_reauthentication_with_the_linked_account_proves_the_user_and_lands_on_its_redirect_path(): void
    {
        $user = $this->persistUser()->setSsoOnly(true);
        $this->link($user);
        $this->provider->identity = new ProviderIdentity('subject', null, null, false, $this->clock->now()->getTimestamp() - 10);
        $this->expectMailer()->expects(self::never())->method('sendSsoAccountLinkedEmail');
        $state = $this->start(SsoAuthorizationRequest::REAUTHENTICATE, '/account', $user);

        $response = $this->returnFrom(['code' => 'code', 'state' => $state], $state);

        self::assertSame('https://app.example.com/account?sso_reauthenticated=google', $response->headers->get('Location'));
        self::assertNull(self::cookie($response, 'api_components'));
        $proof = self::cookie($response, SsoProof::COOKIE);
        self::assertSame(['/_api/', $this->clock->now()->getTimestamp() + 300], [$proof?->getPath(), $proof?->getExpiresTime()]);
        $request = self::jsonRequest();
        $request->cookies->set(SsoProof::COOKIE, $proof->getValue());
        $this->requestStack->push($request);
        self::assertTrue($this->ssoProof->isProvenFor($this->entityManager->find(User::class, $user->getId())));
    }

    /**
     * @return iterable<string, array{string, ?int, bool, string}>
     */
    public static function reauthentications(): iterable
    {
        yield 'another account of the provider' => ['other-subject', 0, true, 'wrong_account'];
        yield 'another account of a provider that reports no time' => ['other-subject', null, false, 'wrong_account'];
        yield 'a sign-in more than five minutes ago' => ['subject', -301, true, 'reauthentication_required'];
        yield 'no time of sign-in' => ['subject', null, true, 'reauthentication_required'];
        yield 'a sign-in too far in the future' => ['subject', 61, true, 'reauthentication_required'];
    }

    #[DataProvider('reauthentications')]
    public function test_a_reauthentication_must_be_a_recent_sign_in_to_the_linked_account(string $subject, ?int $age, bool $reportsTime, string $error): void
    {
        $user = $this->persistUser()->setSsoOnly(true);
        $this->link($user);
        $this->provider->reportsAuthenticationTime = $reportsTime;
        $this->provider->identity = new ProviderIdentity($subject, null, null, false, null === $age ? null : $this->clock->now()->getTimestamp() + $age);
        $state = $this->start(SsoAuthorizationRequest::REAUTHENTICATE, '/account', $user);

        $response = $this->returnFrom(['code' => 'code', 'state' => $state], $state);

        self::assertSame('https://app.example.com/account?sso_error=' . $error, $response->headers->get('Location'));
        self::assertNull(self::cookie($response, SsoProof::COOKIE));
    }

    public function test_a_provider_that_never_reports_when_it_authenticated_is_trusted_to_have_asked(): void
    {
        $user = $this->persistUser()->setSsoOnly(true);
        $this->link($user, 'google', 'subject');
        $this->provider->reportsAuthenticationTime = false;
        $this->provider->identity = new ProviderIdentity('subject', null, null, false);
        $state = $this->start(SsoAuthorizationRequest::REAUTHENTICATE, '/account', $user);

        $response = $this->returnFrom(['code' => 'code', 'state' => $state], $state);

        self::assertSame('https://app.example.com/account?sso_reauthenticated=google', $response->headers->get('Location'));
    }

    public function test_a_reauthentication_through_an_auto_linked_account_of_an_admin_needs_a_link_first(): void
    {
        $user = $this->persistUser()->setRoles(['ROLE_CMS_ADMIN']);
        $this->link($user)->autoLinked = true;
        $this->entityManager->flush();
        $this->provider->identity = new ProviderIdentity('subject', null, null, false, $this->clock->now()->getTimestamp());
        $state = $this->start(SsoAuthorizationRequest::REAUTHENTICATE, '/account', $user);

        $response = $this->returnFrom(['code' => 'code', 'state' => $state], $state);

        self::assertSame('https://app.example.com/account?sso_error=link_required', $response->headers->get('Location'));
        self::assertNull(self::cookie($response, SsoProof::COOKIE));
    }

    public function test_a_reauthentication_for_a_user_who_has_gone_is_refused(): void
    {
        $user = $this->persistUser();
        $state = $this->start(SsoAuthorizationRequest::REAUTHENTICATE, '/account', $user);
        $this->entityManager->remove($user);
        $this->entityManager->flush();
        $this->provider->identity = new ProviderIdentity('subject', null, null, false, $this->clock->now()->getTimestamp());

        $response = $this->returnFrom(['code' => 'code', 'state' => $state], $state);

        self::assertSame('https://app.example.com/account?sso_error=invalid_state', $response->headers->get('Location'));
    }

    private function start(string $purpose, string $redirectPath = '/', ?AbstractUser $user = null): string
    {
        return $this->authorizationRequests->start('google', $purpose, $redirectPath, $user)['state'];
    }

    /**
     * @param array<string, mixed> $query
     */
    private function returnFrom(array $query, ?string $cookie): Response
    {
        return $this->callbackAction()($this->callbackRequest($query, $cookie), 'google');
    }
}
