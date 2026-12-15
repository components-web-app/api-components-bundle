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

use ApiPlatform\Test\Client;
use Silverback\ApiComponentsBundle\Action\Sso\IdentitiesAction;
use Silverback\ApiComponentsBundle\Entity\Sso\SsoAuthorizationRequest;
use Silverback\ApiComponentsBundle\Helper\Sso\SsoProof;
use Silverback\ApiComponentsBundle\Helper\Sso\SsoRateLimiter;
use Silverback\ApiComponentsBundle\Helper\Sso\StateCookie;
use Silverback\ApiComponentsBundle\Security\Http\ProblemResponses;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuthenticationTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\CacheControlTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\CookieTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\EmailTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\TwoFactor\TwoFactorTrait;

final class SsoLinkTest extends FunctionalTestCase
{
    use AuthenticationTrait;
    use CacheControlTrait;
    use CookieTrait;
    use EmailTrait;
    use SsoTrait;
    use TwoFactorTrait;

    public function test_a_signed_in_user_links_an_account_with_their_password(): void
    {
        [$client, $user] = self::signedInClient(['ROLE_SUPER_ADMIN']);

        $query = self::startLink($client, 'google', ['password' => 'password', 'redirect' => '/admin/account']);
        self::provide('google', $query, ['email' => 'admin@gmail.com']);
        self::returnFrom($client, 'google', ['code' => 'provider-code', 'state' => $query['state']]);

        self::assertSame(self::FRONT_END . '/admin/account?sso_linked=google', self::location());
        self::assertResponseHasNoCookie('api_components');
        $identities = self::identities($user);
        self::assertCount(1, $identities);
        self::assertSame('admin@gmail.com', $identities[0]->emailAddress);
        $email = self::assertOneTemplatedEmailSentTo('user@example.com');
        self::assertSame('a***@gmail.com', $email->getContext()['masked_provider_email']);
    }

    public function test_the_link_start_answers_the_authorization_url_and_sets_the_state_cookie(): void
    {
        [$client, $user] = self::signedInClient();

        self::postJson($client, '/sso/github/link', ['password' => 'password']);

        self::assertResponseIsSuccessful();
        self::assertSame(['authorizationUrl'], array_keys($client->getResponse()->toArray()));
        self::assertStringStartsWith('https://github.com/login/oauth/authorize?', $client->getResponse()->toArray()['authorizationUrl']);
        self::assertSame('no-store, private', $client->getResponse()->getHeaders(false)['cache-control'][0]);
        self::responseCookie(StateCookie::NAME);
        $request = static::getEntityManager()->getRepository(SsoAuthorizationRequest::class)->findAll()[0];
        self::assertSame(SsoAuthorizationRequest::LINK, $request->purpose);
        self::assertSame((string) $user->getId(), $request->userId);
        self::assertSame('/', $request->redirectPath);
    }

    public function test_link_starts_are_limited_per_network_with_the_shared_reasoned_answer(): void
    {
        [$client] = self::signedInClient();
        $client->getKernelBrowser()->setServerParameter('REMOTE_ADDR', '2001:db8:aaaa:dddd::1');
        $counter = static::getContainer()->get('silverback.api_components.security.attempt_counter');
        for ($i = 0; $i < SsoRateLimiter::LIMIT; ++$i) {
            $counter->consume(SsoRateLimiter::KEY_PREFIX . '20010db8aaaadddd', SsoRateLimiter::LIMIT, SsoRateLimiter::WINDOW_SECONDS);
        }
        static::rebootKernel();

        self::postJson($client, '/sso/github/link', ['password' => 'password']);

        self::assertResponseStatusCodeSame(429);
        $headers = $client->getResponse()->getHeaders(false);
        self::assertSame('application/problem+json', $headers['content-type'][0]);
        self::assertSame('no-store, private', $headers['cache-control'][0]);
        self::assertResponseHeaderIsSecondsBetween('retry-after', SsoRateLimiter::WINDOW_SECONDS - 5, SsoRateLimiter::WINDOW_SECONDS);
        self::assertSame(['title' => 'An error occurred', 'status' => 429, 'detail' => 'Too many requests. Try again shortly.', 'reason' => 'too_many_requests'], $client->getResponse()->toArray(false));
        self::assertSame(0, static::getEntityManager()->getRepository(SsoAuthorizationRequest::class)->count([]));
    }

    public function test_linking_needs_a_signed_in_user(): void
    {
        $client = self::ssoClient();

        self::postJson($client, '/sso/google/link', ['password' => 'password']);

        self::assertResponseStatusCodeSame(401);
    }

    public function test_linking_needs_the_current_password(): void
    {
        [$client] = self::signedInClient();

        self::postJson($client, '/sso/google/link', []);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('password', $client->getResponse()->toArray(false)['violations'][0]['propertyPath']);

        self::postJson($client, '/sso/google/link', ['password' => 'wrong']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('The password is not correct.', $client->getResponse()->toArray(false)['violations'][0]['message']);
        self::assertSame(0, static::getEntityManager()->getRepository(SsoAuthorizationRequest::class)->count([]));
    }

    public function test_linking_needs_a_two_factor_code_when_the_user_has_two_factor(): void
    {
        $client = self::ssoClient();
        $user = self::createUser(['ROLE_USER']);
        $totp = self::enableTotp($user);
        self::signInWithCode($client, $totp['secret']);

        self::postJson($client, '/sso/google/link', ['password' => 'password']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(ProblemResponses::CODE_PROPERTY, $client->getResponse()->toArray(false)['violations'][0]['propertyPath']);

        self::postJson($client, '/sso/google/link', ['password' => 'password', ProblemResponses::CODE_PROPERTY => $totp['recoveryCodes'][0]]);
        self::assertResponseIsSuccessful();
    }

    public function test_an_sso_only_user_links_after_a_fresh_sign_in_at_a_provider_they_have_linked(): void
    {
        [$client, $user] = self::signedInClient();
        self::linkIdentity($user, 'google', 'google-subject');
        self::updateUser($user, ['ssoOnly' => true]);

        self::postJson($client, '/sso/github/link', ['password' => 'password']);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(SsoProof::REAUTHENTICATION_REQUIRED, $client->getResponse()->toArray(false)['reason']);
        self::reauthenticate($client, 'google');
        self::postJson($client, '/sso/github/link', []);

        self::assertResponseIsSuccessful();
    }

    public function test_a_second_account_of_the_same_provider_is_refused(): void
    {
        [$client, $user] = self::signedInClient();
        self::linkIdentity($user, 'google', 'google-subject');

        self::postJson($client, '/sso/google/link', ['password' => 'password']);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('provider', $client->getResponse()->toArray(false)['violations'][0]['propertyPath']);
    }

    public function test_an_account_linked_to_another_user_is_refused(): void
    {
        [$client, $user] = self::signedInClient();
        self::linkIdentity(self::createUser(['ROLE_USER'], 'other_user', 'other@example.com'), 'google', 'google-subject');

        $query = self::startLink($client, 'google', ['password' => 'password', 'redirect' => '/account']);
        self::provide('google', $query);
        self::returnFrom($client, 'google', ['code' => 'provider-code', 'state' => $query['state']]);

        self::assertSame(self::FRONT_END . '/account?sso_error=already_linked', self::location());
        self::assertSame([], self::identities($user));
        self::assertNoEmailSent();
    }

    public function test_a_failed_link_lands_on_its_redirect_path(): void
    {
        [$client] = self::signedInClient();

        $query = self::startLink($client, 'google', ['password' => 'password', 'redirect' => '/account']);
        self::returnFrom($client, 'google', ['error' => 'access_denied', 'state' => $query['state']]);

        self::assertSame(self::FRONT_END . '/account?sso_error=cancelled', self::location());
    }

    public function test_an_unknown_provider_is_not_found(): void
    {
        [$client] = self::signedInClient();

        self::postJson($client, '/sso/okta/link', ['password' => 'password']);

        self::assertResponseStatusCodeSame(404);
    }

    public function test_the_linked_accounts_are_listed_for_the_signed_in_user_only(): void
    {
        [$client, $user] = self::signedInClient();
        self::linkIdentity($user, 'microsoft', self::TENANT . ':' . self::OBJECT_ID, 'user@example.com');
        self::linkIdentity($user, 'google', 'google-subject');
        self::linkIdentity(self::createUser(['ROLE_USER'], 'other_user', 'other@example.com'), 'github', '1');

        $client->request('GET', self::API . '/sso/identities');

        self::assertResponseIsSuccessful();
        self::assertSame('no-store, private', $client->getResponse()->getHeaders(false)['cache-control'][0]);
        $identities = $client->getResponse()->toArray()['identities'];
        self::assertSame(['google', 'microsoft'], array_column($identities, 'provider'));
        self::assertSame(['Google', 'Microsoft'], array_column($identities, 'name'));
        self::assertSame([null, 'user@example.com'], array_column($identities, 'email'));
        self::assertSame(['provider', 'name', 'email', 'linkedAt', 'lastUsedAt', 'needsRelink'], array_keys($identities[0]));
        self::assertSame([false, false], array_column($identities, 'needsRelink'));
    }

    public function test_listing_needs_a_signed_in_user(): void
    {
        $client = self::ssoClient();

        $client->request('GET', self::API . '/sso/identities');

        self::assertResponseStatusCodeSame(401);
    }

    public function test_an_account_is_unlinked_and_the_user_told(): void
    {
        [$client, $user] = self::signedInClient();
        self::linkIdentity($user, 'google', 'google-subject', 'user@gmail.com');

        $client->request('POST', self::API . '/sso/identities/google/unlink', ['json' => ['password' => 'password']]);

        self::assertResponseStatusCodeSame(204);
        self::assertSame([], self::identities($user));
        $email = self::assertOneTemplatedEmailSentTo('user@example.com');
        self::assertSame('An account was removed from your sign-in', $email->getSubject());
        self::assertSame('u***@gmail.com', $email->getContext()['masked_provider_email']);
    }

    public function test_the_last_way_to_sign_in_is_never_unlinked(): void
    {
        [$client, $user] = self::signedInClient();
        self::linkIdentity($user, 'google', 'google-subject');
        self::updateUser($user, ['ssoOnly' => true]);
        self::reauthenticate($client, 'google');

        $client->request('POST', self::API . '/sso/identities/google/unlink', ['json' => []]);

        self::assertResponseStatusCodeSame(422);
        $violation = $client->getResponse()->toArray(false)['violations'][0];
        self::assertSame('provider', $violation['propertyPath']);
        self::assertSame(IdentitiesAction::LAST_WAY_CODE, $violation['code']);
        self::assertCount(1, self::identities($user));
        self::assertNoEmailSent();
    }

    public function test_an_sso_only_user_with_another_account_unlinks_one(): void
    {
        [$client, $user] = self::signedInClient();
        self::linkIdentity($user, 'google', 'google-subject');
        self::linkIdentity($user, 'github', '583231');
        self::updateUser($user, ['ssoOnly' => true]);
        self::reauthenticate($client, 'google');

        $client->request('POST', self::API . '/sso/identities/google/unlink', ['json' => []]);

        self::assertResponseStatusCodeSame(204);
        self::assertSame(['github'], array_map(static fn ($identity): string => $identity->provider, self::identities($user)));
    }

    public function test_an_account_is_never_unlinked_by_a_delete(): void
    {
        [$client, $user] = self::signedInClient();
        self::linkIdentity($user, 'google', 'google-subject');

        $client->request('DELETE', self::API . '/sso/identities/google', ['json' => ['password' => 'password']]);

        self::assertContains($client->getResponse()->getStatusCode(), [404, 405]);
        self::assertCount(1, self::identities($user));
    }

    public function test_unlinking_an_account_that_is_not_linked_is_not_found(): void
    {
        [$client] = self::signedInClient();

        $client->request('POST', self::API . '/sso/identities/google/unlink', ['json' => ['password' => 'password']]);

        self::assertResponseStatusCodeSame(404);
    }

    public function test_the_link_and_unlink_emails_can_be_switched_off(): void
    {
        static::bootKernel(['bundleConfig' => ['user' => ['emails' => ['sso_linked' => ['enabled' => false], 'sso_unlinked' => ['enabled' => false]]]]]);
        [$client, $user] = self::signedInClient();

        $query = self::startLink($client, 'google', ['password' => 'password']);
        self::provide('google', $query);
        self::returnFrom($client, 'google', ['code' => 'provider-code', 'state' => $query['state']]);
        self::assertSame(self::FRONT_END . '/?sso_linked=google', self::location());
        self::assertNoEmailSent();
        $client->request('POST', self::API . '/sso/identities/google/unlink', ['json' => ['password' => 'password']]);
        self::assertResponseStatusCodeSame(204);
        self::assertNoEmailSent();
    }

    public function test_deleting_a_user_deletes_their_links(): void
    {
        $user = self::createUser(['ROLE_USER']);
        self::linkIdentity($user, 'google', 'google-subject');
        $manager = static::getEntityManager();

        $manager->remove($manager->find(User::class, $user->getId()));
        $manager->flush();

        self::assertSame(0, $manager->getConnection()->fetchOne('SELECT COUNT(*) FROM _acb_sso_identity'));
    }

    /**
     * @param list<string> $roles
     *
     * @return array{Client, User}
     */
    private static function signedInClient(array $roles = ['ROLE_USER']): array
    {
        $client = self::ssoClient();
        $user = self::createUser($roles);
        self::signIn($client);
        self::assertResponseIsSuccessful();
        self::useJwtCookieFromResponse($client);

        return [$client, $user];
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, string>
     */
    private static function startLink(Client $client, string $provider, array $body): array
    {
        self::postJson($client, '/sso/' . $provider . '/link', $body);
        self::assertResponseIsSuccessful();
        parse_str((string) parse_url($client->getResponse()->toArray()['authorizationUrl'], \PHP_URL_QUERY), $query);

        return array_map(strval(...), $query);
    }
}
