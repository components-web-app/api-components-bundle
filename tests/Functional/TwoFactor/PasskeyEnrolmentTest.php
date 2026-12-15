<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Functional\TwoFactor;

use ApiPlatform\Test\Client;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLog;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorCookies;
use Silverback\ApiComponentsBundle\Security\Http\ProblemResponses;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuthenticationTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\CookieTrait;
use Silverback\ApiComponentsBundle\Tests\Helper\TwoFactor\SoftwareAuthenticator;

final class PasskeyEnrolmentTest extends FunctionalTestCase
{
    use AuthenticationTrait;
    use CookieTrait;
    use TwoFactorTrait;

    private const string FRONT_END = 'https://app.example.com';
    private const array REQUIRED = ['bundleConfig' => ['two_factor' => ['required_roles' => ['ROLE_CMS_ADMIN']]]];

    public function test_the_status_lists_the_methods_the_user_may_set_up(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_USER']);
        self::signIn($client);

        $client->request('GET', self::BASE . '/2fa');
        self::assertSame(['totp', 'passkey'], $client->getResponse()->toArray()['enrolMethods']);
        self::assertTrue($client->getResponse()->toArray()['passkeysAvailable']);

        $secret = self::enableTotp($user)['secret'];
        $client->getKernelBrowser()->getCookieJar()->clear();
        self::signInWithCode($client, $secret);
        $client->request('GET', self::BASE . '/2fa');
        self::assertSame(['passkey'], $client->getResponse()->toArray()['enrolMethods']);
    }

    public function test_a_first_passkey_turns_two_factor_on_and_returns_the_recovery_codes(): void
    {
        $other = static::createClient();
        $user = self::createUser(['ROLE_USER']);
        self::signIn($other);
        $client = static::createClient();
        self::signIn($client);
        self::assertSame(2, self::refreshSessions($user));

        self::postJson($client, '/2fa/passkeys/options', ['password' => 'wrong']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('password', $client->getResponse()->toArray(false)['violations'][0]['propertyPath']);
        self::postJson($client, '/2fa/passkeys/options', ['password' => 'password']);
        self::assertResponseIsSuccessful();
        self::postJson($client, '/2fa/passkeys', ['name' => 'Laptop', 'credential' => (new SoftwareAuthenticator())->register($client->getResponse()->toArray(), self::FRONT_END)]);

        self::assertResponseStatusCodeSame(200);
        $body = $client->getResponse()->toArray();
        self::assertSame(['recoveryCodes'], array_keys($body));
        self::assertCount(10, $body['recoveryCodes']);
        self::responseCookie('api_components');
        self::assertTrue(self::reloadUser($user)->isTwoFactorEnabled());
        self::assertSame(1, self::refreshSessions($user));
        self::assertSame(1, self::auditCount(AuditLog::TWO_FACTOR_ENABLED));
        $client->request('GET', self::BASE . '/2fa');
        $status = $client->getResponse()->toArray();
        self::assertSame(['passkey', 'recovery'], $status['methods']);
        self::assertSame(['totp', 'passkey'], $status['enrolMethods']);
        self::assertSame(['Laptop'], array_column($status['passkeys'], 'name'));
    }

    public function test_a_passkey_set_up_first_signs_in_as_the_second_factor(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_USER']);
        self::signIn($client);
        $authenticator = new SoftwareAuthenticator();
        self::addFirstPasskey($client, $authenticator, ['password' => 'password']);
        $client->getKernelBrowser()->getCookieJar()->clear();

        self::signIn($client);
        self::assertSame(['passkey', 'recovery'], $client->getResponse()->toArray()['twoFactor']['methods']);
        self::postJson($client, '/2fa/passkey_options');
        self::postJson($client, '/2fa/verify', ['code' => $authenticator->assert($client->getResponse()->toArray(), self::FRONT_END, (string) $user->getId())]);

        self::assertResponseStatusCodeSame(204);
        self::responseCookie('api_components');
    }

    public function test_a_required_user_signing_in_sets_up_a_passkey_with_the_enrolment_cookie(): void
    {
        static::bootKernel(self::REQUIRED);
        $client = static::createClient();
        $user = self::createUser(['ROLE_ADMIN']);
        self::signIn($client);
        self::assertResponseStatusCodeSame(403);

        $client->request('GET', self::BASE . '/2fa');
        self::assertResponseIsSuccessful();
        self::assertTrue($client->getResponse()->toArray()['required']);
        self::assertSame(['totp', 'passkey'], $client->getResponse()->toArray()['enrolMethods']);
        $codes = self::addFirstPasskey($client, new SoftwareAuthenticator(), []);

        self::assertCount(10, $codes);
        self::responseCookie('api_components');
        self::assertLessThan(time(), self::responseCookie(TwoFactorCookies::ENROLMENT)->getExpiresTime());
        self::assertSame(1, self::refreshSessions($user));
        $client->request('GET', self::BASE . '/me');
        self::assertResponseIsSuccessful();
        $client->request('GET', self::BASE . '/2fa');
        self::assertSame(['Passkey'], array_column($client->getResponse()->toArray()['passkeys'], 'name'));
    }

    public function test_the_enrolment_cookie_alone_reads_the_status_of_an_unenrolled_user(): void
    {
        static::bootKernel(self::REQUIRED);
        $client = static::createClient();
        self::createUser(['ROLE_ADMIN']);
        self::signIn($client);

        $client->request('GET', self::BASE . '/2fa');

        self::assertResponseIsSuccessful();
        self::assertSame('no-store, private', $client->getResponse()->getHeaders()['cache-control'][0]);
        self::assertSame([
            'enabled' => false,
            'methods' => [],
            'enrolMethods' => ['totp', 'passkey'],
            'required' => true,
            'recoveryCodesRemaining' => 0,
            'passkeysAvailable' => true,
            'passkeys' => [],
            'trustedDeviceDays' => null,
            'setupSkipDays' => 30,
            'setupSkip' => null,
            'canSkipSetup' => true,
            'setupSkipDeadlineEnforced' => false,
        ], $client->getResponse()->toArray());
    }

    public function test_a_required_users_session_without_the_second_factor_sets_up_a_passkey_with_the_password(): void
    {
        static::bootKernel(self::REQUIRED);
        $client = static::createClient();
        self::loginWithRoles($client, ['ROLE_ADMIN']);

        self::postJson($client, '/2fa/passkeys/options');
        self::assertResponseStatusCodeSame(422);
        self::assertSame('password', $client->getResponse()->toArray(false)['violations'][0]['propertyPath']);
        self::addFirstPasskey($client, new SoftwareAuthenticator(), ['password' => 'password']);

        $client->request('GET', self::BASE . '/me');
        self::assertResponseIsSuccessful();
    }

    public function test_an_authenticator_app_is_added_beside_a_passkey_without_new_recovery_codes(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_USER']);
        self::signIn($client);
        $codes = self::addFirstPasskey($client, new SoftwareAuthenticator(), ['password' => 'password']);

        self::postJson($client, '/2fa/totp', ['password' => 'password']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('code', $client->getResponse()->toArray(false)['violations'][0]['propertyPath']);
        self::postJson($client, '/2fa/totp', ['password' => 'password', 'code' => $codes[0]]);
        self::assertResponseIsSuccessful();
        parse_str((string) parse_url($client->getResponse()->toArray()['otpauthUri'], \PHP_URL_QUERY), $query);
        self::postJson($client, '/2fa/totp/confirm', ['code' => self::totpCode((string) $query['secret'])]);

        self::assertResponseStatusCodeSame(204);
        self::assertSame(1, self::refreshSessions($user));
        $client->request('GET', self::BASE . '/2fa');
        $status = $client->getResponse()->toArray();
        self::assertSame(['totp', 'passkey', 'recovery'], $status['methods']);
        self::assertSame(['passkey'], $status['enrolMethods']);
        self::assertSame(9, $status['recoveryCodesRemaining']);
    }

    public function test_an_authenticator_app_not_yet_confirmed_beside_a_passkey_signs_nothing_in(): void
    {
        $client = static::createClient();
        self::createUser(['ROLE_USER']);
        self::signIn($client);
        $codes = self::addFirstPasskey($client, new SoftwareAuthenticator(), ['password' => 'password']);
        self::postJson($client, '/2fa/totp', ['password' => 'password', 'code' => $codes[0]]);
        parse_str((string) parse_url($client->getResponse()->toArray()['otpauthUri'], \PHP_URL_QUERY), $query);
        $client->getKernelBrowser()->getCookieJar()->clear();

        self::signIn($client);
        self::assertSame(['passkey', 'recovery'], $client->getResponse()->toArray()['twoFactor']['methods']);
        self::postJson($client, '/2fa/verify', ['code' => self::totpCode((string) $query['secret'])]);

        self::assertResponseStatusCodeSame(422);
    }

    public function test_the_only_passkey_cannot_be_removed_while_it_is_the_only_second_factor(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_USER']);
        self::signIn($client);
        $codes = self::addFirstPasskey($client, new SoftwareAuthenticator(), ['password' => 'password']);
        $client->request('GET', self::BASE . '/2fa');
        $id = $client->getResponse()->toArray()['passkeys'][0]['id'];

        self::postJson($client, '/2fa/passkeys/' . $id . '/delete', ['password' => 'password', 'code' => $codes[0]]);

        self::assertResponseStatusCodeSame(409);
        self::assertSame(ProblemResponses::LAST_FACTOR, $client->getResponse()->toArray(false)['reason']);
        $client->request('GET', self::BASE . '/2fa');
        self::assertSame([$id], array_column($client->getResponse()->toArray()['passkeys'], 'id'));
        self::assertTrue(self::reloadUser($user)->isTwoFactorEnabled());

        self::postJson($client, '/2fa/disable', ['password' => 'password', 'code' => $codes[0]]);
        self::assertResponseStatusCodeSame(204);
        self::assertFalse(self::reloadUser($user)->isTwoFactorEnabled());
    }

    /**
     * @param array<string, mixed> $stepUp
     *
     * @return list<string>
     */
    private static function addFirstPasskey(Client $client, SoftwareAuthenticator $authenticator, array $stepUp): array
    {
        self::postJson($client, '/2fa/passkeys/options', $stepUp);
        self::assertResponseIsSuccessful();
        self::postJson($client, '/2fa/passkeys', ['credential' => $authenticator->register($client->getResponse()->toArray(), self::FRONT_END)]);
        self::assertResponseStatusCodeSame(200);

        return $client->getResponse()->toArray()['recoveryCodes'];
    }

    private static function auditCount(string $event): int
    {
        return (int) static::getEntityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM _acb_audit_log_entry WHERE event = ?', [$event]);
    }
}
