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
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use Silverback\ApiComponentsBundle\AuditLog\Entity\AuditLogEntry;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Stub\SsoProviderStub;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuthenticationTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\CookieTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\EmailTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\LogRecordsTrait;

final class SsoOidcTest extends FunctionalTestCase
{
    use AuthenticationTrait;
    use CookieTrait;
    use EmailTrait;
    use LogRecordsTrait;
    use SsoTrait;

    private const string PROVIDER = SsoProviderStub::OIDC_PROVIDER;

    public function test_the_start_goes_to_the_discovered_authorization_endpoint(): void
    {
        $client = self::ssoClient();

        $client->request('GET', self::API . '/sso/acme/start');

        self::assertResponseStatusCodeSame(302);
        self::assertStringStartsWith(SsoProviderStub::OIDC_AUTHORIZATION_ENDPOINT . '?response_type=code&client_id=acme-client-id&redirect_uri=https%3A%2F%2Fexample.com%2Fsso%2Facme%2Fcallback&scope=openid%20email%20profile&', self::location());
        self::assertSame(['S256'], [self::locationQuery()['code_challenge_method']]);
        self::responseCookie('cwa_sso_state');
    }

    public function test_a_linked_account_signs_in_and_the_identity_stores_the_provider_name(): void
    {
        $client = self::ssoClient();
        $user = self::createUser(['ROLE_USER']);
        self::linkIdentity($user, self::PROVIDER, 'acme-subject');

        self::signInWith($client, self::PROVIDER, ['sub' => 'acme-subject'], '/account');

        self::assertSame(self::FRONT_END . '/account', self::location());
        self::responseCookie('api_components');
        self::assertSame(['acme', 'acme-subject'], [self::identities($user)[0]->provider, self::identities($user)[0]->subject]);
        $entry = static::getEntityManager()->getRepository(AuditLogEntry::class)->findOneBy(['event' => 'sign_in']);
        self::assertSame('sso_acme', $entry?->reason);
    }

    public function test_a_verified_email_in_an_allowed_domain_links_an_existing_user(): void
    {
        $client = self::ssoClient();
        $user = self::createUser(['ROLE_USER']);

        self::signInWith($client, self::PROVIDER);

        self::assertSame(self::FRONT_END . '/', self::location());
        self::responseCookie('api_components');
        $identities = self::identities($user);
        self::assertSame([['acme', 'google-subject', true]], array_map(static fn ($identity): array => [$identity->provider, $identity->subject, $identity->autoLinked], $identities));
        self::assertSame('Acme sign-in', self::assertOneTemplatedEmailSentTo('user@example.com')->getContext()['provider_name']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function refusedTokens(): iterable
    {
        yield 'another issuer' => [['iss' => 'https://idp.example.org/realms/other']];
        yield 'the issuer with a trailing slash' => [['iss' => SsoProviderStub::OIDC_ISSUER . '/']];
        yield 'another audience' => [['aud' => 'google-client-id']];
        yield 'another nonce' => [['nonce' => 'another-nonce']];
    }

    /**
     * @param array<string, mixed> $claims
     */
    #[DataProvider('refusedTokens')]
    public function test_an_id_token_not_issued_for_this_sign_in_is_refused(array $claims): void
    {
        $client = self::ssoClient();
        self::linkIdentity(self::createUser(['ROLE_USER']), self::PROVIDER, 'google-subject');

        self::signInWith($client, self::PROVIDER, $claims);

        self::assertLandedOnLogin(['sso_error' => 'provider_error']);
        self::assertResponseHasNoCookie('api_components');
    }

    public function test_an_id_token_from_an_earlier_sign_in_is_not_accepted_again(): void
    {
        $client = self::ssoClient();
        self::linkIdentity(self::createUser(['ROLE_USER']), self::PROVIDER, 'google-subject');
        $first = self::start($client, self::PROVIDER);
        $idToken = SsoProviderStub::idToken(self::claimsFor(self::PROVIDER, $first['nonce']));
        SsoProviderStub::willReturnIdToken(self::PROVIDER, $idToken);
        self::returnFrom($client, self::PROVIDER, ['code' => 'provider-code', 'state' => $first['state']]);
        self::assertSame(self::FRONT_END . '/', self::location());

        $second = self::start($client, self::PROVIDER);
        self::returnFrom($client, self::PROVIDER, ['code' => 'provider-code', 'state' => $second['state']]);

        self::assertLandedOnLogin(['sso_error' => 'provider_error']);
        self::assertResponseHasNoCookie('api_components');
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function unvouchedEmails(): iterable
    {
        yield 'an unverified email' => [['email_verified' => false]];
        yield 'no verified claim' => [['email_verified' => null]];
        yield 'a domain outside allowed_domains' => [['email' => 'user@example.org']];
    }

    /**
     * @param array<string, mixed> $claims
     */
    #[DataProvider('unvouchedEmails')]
    public function test_an_email_the_provider_does_not_vouch_for_never_links(array $claims): void
    {
        $client = self::ssoClient();
        $user = self::createUser(['ROLE_USER']);
        self::createUser(['ROLE_USER'], 'other_user', 'user@example.org');
        $authorization = self::start($client, self::PROVIDER);
        SsoProviderStub::willIssue(self::PROVIDER, array_filter(array_replace(self::claimsFor(self::PROVIDER, $authorization['nonce']), $claims), static fn (mixed $value): bool => null !== $value));

        self::returnFrom($client, self::PROVIDER, ['code' => 'provider-code', 'state' => $authorization['state']]);

        self::assertLandedOnLogin(['sso_error' => 'unknown_account']);
        self::assertResponseHasNoCookie('api_components');
        self::assertSame([], self::identities($user));
    }

    public function test_an_admin_is_never_linked_by_email(): void
    {
        $client = self::ssoClient();
        $user = self::createUser(['ROLE_CMS_ADMIN']);

        self::signInWith($client, self::PROVIDER);

        self::assertLandedOnLogin(['sso_error' => 'link_required']);
        self::assertResponseHasNoCookie('api_components');
        self::assertSame([], self::identities($user));
    }

    public function test_a_failed_discovery_is_logged_lands_on_provider_error_and_leaves_the_presets_working(): void
    {
        $client = self::ssoClient();
        self::linkIdentity(self::createUser(['ROLE_USER']), 'google', 'google-subject');
        SsoProviderStub::takeDiscoveryDown();

        $client->request('GET', self::API . '/sso/acme/start');

        self::assertLandedOnLogin(['sso_error' => 'provider_error']);
        self::assertLogged('the failed discovery', static fn (LogRecord $record): bool => Level::Error === $record->level && 'The OpenID Connect discovery of {issuer} failed: {message}' === $record->message && SsoProviderStub::OIDC_ISSUER === $record->context['issuer']);
        self::signInWith($client, 'google');
        self::assertSame(self::FRONT_END . '/', self::location());
        $client->request('GET', self::API . '/sso/providers');
        self::assertContains('acme', array_column($client->getResponse()->toArray()['providers'], 'id'));
    }

    public function test_a_failed_discovery_at_the_callback_lands_on_provider_error(): void
    {
        $client = self::ssoClient();
        self::linkIdentity(self::createUser(['ROLE_USER']), self::PROVIDER, 'google-subject');
        $authorization = self::start($client, self::PROVIDER);
        SsoProviderStub::takeDiscoveryDown();

        self::returnFrom($client, self::PROVIDER, ['code' => 'provider-code', 'state' => $authorization['state']]);

        self::assertLandedOnLogin(['sso_error' => 'provider_error']);
        self::assertResponseHasNoCookie('api_components');
    }

    public function test_the_linked_identities_name_a_generic_provider_by_its_label_as_the_presets_are_named(): void
    {
        $client = self::signedInClient();

        $client->request('GET', self::API . '/sso/identities');

        self::assertResponseIsSuccessful();
        self::assertSame([['acme', 'Acme sign-in'], ['google', 'Google']], array_map(static fn (array $identity): array => [$identity['provider'], $identity['name']], $client->getResponse()->toArray()['identities']));
    }

    public function test_a_reauthentication_start_during_a_failed_discovery_is_a_502_naming_the_reason(): void
    {
        $client = self::signedInClient();
        SsoProviderStub::takeDiscoveryDown();

        $client->request('POST', self::API . '/sso/acme/reauthenticate', ['json' => ['redirect' => '/account']]);

        self::assertResponseStatusCodeSame(502);
        self::assertSame(['status' => 502, 'detail' => 'Acme sign-in is not available. Try again later.', 'reason' => 'provider_error'], array_intersect_key($client->getResponse()->toArray(false), ['status' => true, 'detail' => true, 'reason' => true]));
        self::assertSame('no-store, private', $client->getResponse()->getHeaders(false)['cache-control'][0]);
    }

    public function test_a_reauthentication_without_an_authentication_time_is_refused(): void
    {
        $client = self::signedInClient();

        self::reauthenticate($client, self::PROVIDER, ['auth_time' => null]);

        self::assertSame(self::FRONT_END . '/account?sso_error=reauthentication_required', self::location());
        self::assertResponseHasNoCookie('cwa_sso_proof');
    }

    public function test_a_reauthentication_with_a_recent_authentication_time_issues_the_proof(): void
    {
        $client = self::signedInClient();

        self::reauthenticate($client, self::PROVIDER);

        self::assertSame(self::FRONT_END . '/account?sso_reauthenticated=acme', self::location());
        self::responseCookie('cwa_sso_proof');
    }

    private static function signedInClient(): Client
    {
        $client = self::ssoClient();
        $user = self::createUser(['ROLE_USER']);
        self::linkIdentity($user, 'google', 'google-subject');
        self::linkIdentity($user, self::PROVIDER, 'google-subject');
        self::signInWith($client, 'google');
        self::assertSame(self::FRONT_END . '/', self::location());
        self::useJwtCookieFromResponse($client);

        return $client;
    }
}
