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
use Silverback\ApiComponentsBundle\Security\PasswordAttemptLimiter;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuthenticationTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\CookieTrait;
use Silverback\ApiComponentsBundle\TwoFactor\TotpAuthenticator;
use Silverback\ApiComponentsBundle\TwoFactor\TwoFactorRequests;

final class TwoFactorEnrolmentTest extends FunctionalTestCase
{
    use AuthenticationTrait;
    use CookieTrait;
    use TwoFactorTrait;

    public function test_five_wrong_passwords_are_a_429_that_says_too_many_attempts(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_USER']);
        self::spendAttempts(TwoFactorRequests::PASSWORD_KEY_PREFIX . $user->getId(), PasswordAttemptLimiter::LIMIT, PasswordAttemptLimiter::WINDOW_SECONDS);
        self::addBearerToken($client, self::reloadUser($user));

        self::postJson($client, '/2fa/totp', ['password' => 'password']);

        $body = self::assertTwoFactorLimit($client, 'too_many_attempts', 900);
        self::assertSame('Too many password attempts. Try again later.', $body['detail']);
        self::assertArrayNotHasKey('until', $body);
    }

    public function test_starting_needs_the_password(): void
    {
        $client = static::createClient();
        self::signedIn($client);

        self::postJson($client, '/2fa/totp', ['password' => 'wrong']);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('password', $client->getResponse()->toArray(false)['violations'][0]['propertyPath']);
    }

    public function test_starting_returns_an_otpauth_uri_issued_by_the_website(): void
    {
        $client = static::createClient();
        self::signedIn($client);

        self::postJson($client, '/2fa/totp', ['password' => 'password']);

        self::assertResponseIsSuccessful();
        $uri = $client->getResponse()->toArray()['otpauthUri'];
        self::assertStringStartsWith('otpauth://totp/New%20Website%3Anew_user?', $uri);
        self::assertStringContainsString('issuer=New%20Website', $uri);
    }

    public function test_an_unconfirmed_secret_signs_nothing_in(): void
    {
        $client = static::createClient();
        self::signedIn($client);
        self::postJson($client, '/2fa/totp', ['password' => 'password']);
        $client->getKernelBrowser()->getCookieJar()->clear();

        self::signIn($client);

        self::assertResponseStatusCodeSame(204);
    }

    public function test_confirming_returns_ten_recovery_codes_once_and_reissues_the_session(): void
    {
        $client = static::createClient();
        $user = self::signedIn($client);
        $secret = self::startTotp($client);

        self::postJson($client, '/2fa/totp/confirm', ['code' => TotpAuthenticator::codeAt($secret, time())]);

        self::assertResponseIsSuccessful();
        $codes = $client->getResponse()->toArray()['recoveryCodes'];
        self::assertCount(10, $codes);
        foreach ($codes as $code) {
            self::assertMatchesRegularExpression('/\A[A-Z2-7]{10}\z/', $code);
        }
        self::responseCookie('api_components');
        self::assertTrue(self::reloadUser($user)->isTwoFactorEnabled());
        self::assertSame(1, self::refreshSessions($user));
        $client->request('GET', self::BASE . '/2fa');
        self::assertSame(10, $client->getResponse()->toArray()['recoveryCodesRemaining']);
        self::assertArrayNotHasKey('recoveryCodes', $client->getResponse()->toArray());
    }

    public function test_confirming_with_a_wrong_code_leaves_two_factor_off(): void
    {
        $client = static::createClient();
        $user = self::signedIn($client);
        self::startTotp($client);

        self::postJson($client, '/2fa/totp/confirm', ['code' => '000000']);

        self::assertResponseStatusCodeSame(422);
        self::assertFalse(self::reloadUser($user)->isTwoFactorEnabled());
    }

    public function test_turning_on_expires_every_other_session(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_USER']);
        self::signIn($client);
        $other = static::createClient();
        self::signIn($other);
        self::assertSame(2, self::refreshSessions($user));
        $secret = self::startTotp($client);

        self::postJson($client, '/2fa/totp/confirm', ['code' => TotpAuthenticator::codeAt($secret, time())]);

        self::assertSame(1, self::refreshSessions($user));
    }

    public function test_turning_off_needs_the_password_and_a_code(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_USER']);
        $secret = self::enableTotp($user)['secret'];
        self::signInWithCode($client, $secret);

        self::postJson($client, '/2fa/disable', ['password' => 'password']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('code', $client->getResponse()->toArray(false)['violations'][0]['propertyPath']);
        self::postJson($client, '/2fa/disable', ['password' => 'wrong', 'code' => self::totpCode($secret, 1)]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('password', $client->getResponse()->toArray(false)['violations'][0]['propertyPath']);

        self::postJson($client, '/2fa/disable', ['password' => 'password', 'code' => self::totpCode($secret, 1)]);

        self::assertResponseStatusCodeSame(204);
        $reloaded = self::reloadUser($user);
        self::assertFalse($reloaded->isTwoFactorEnabled());
        self::assertNull($reloaded->getTwoFactorSecret());
        self::assertSame(1, self::refreshSessions($user));
    }

    public function test_regenerating_recovery_codes_invalidates_the_old_ones(): void
    {
        $client = static::createClient();
        $enabled = self::enableTotp(self::createUser(['ROLE_USER']));
        self::signInWithCode($client, $enabled['secret']);

        self::postJson($client, '/2fa/recovery_codes', ['password' => 'password', 'code' => self::totpCode($enabled['secret'], 1)]);

        self::assertResponseIsSuccessful();
        self::assertCount(10, $client->getResponse()->toArray()['recoveryCodes']);
        $client->getKernelBrowser()->getCookieJar()->clear();
        self::signIn($client);
        self::postJson($client, '/2fa/verify', ['code' => $enabled['recoveryCodes'][0]]);
        self::assertResponseStatusCodeSame(422);
    }

    public function test_status_needs_a_session(): void
    {
        $client = static::createClient();

        $client->request('GET', self::BASE . '/2fa');

        self::assertResponseStatusCodeSame(401);
    }

    public function test_the_secret_never_appears_in_any_response(): void
    {
        $client = static::createClient();
        self::signedIn($client);
        $secret = self::startTotp($client);
        self::postJson($client, '/2fa/totp/confirm', ['code' => TotpAuthenticator::codeAt($secret, time())]);
        $confirmed = $client->getResponse()->getContent();
        $client->request('GET', self::BASE . '/2fa');
        $status = $client->getResponse()->getContent();
        $client->request('GET', self::BASE . '/me');
        $me = $client->getResponse()->getContent();

        foreach ([$confirmed, $status, $me] as $content) {
            self::assertStringNotContainsString($secret, $content);
            self::assertStringNotContainsString('twoFactorSecret', $content);
        }
    }

    public function test_the_secret_is_encrypted_at_rest(): void
    {
        $client = static::createClient();
        $user = self::signedIn($client);
        $secret = self::startTotp($client);

        $stored = static::getEntityManager()->getConnection()->fetchOne('SELECT two_factor_secret FROM ' . static::getEntityManager()->getClassMetadata(User::class)->getTableName() . ' WHERE id = ?', [(string) $user->getId()]);

        self::assertIsString($stored);
        self::assertStringNotContainsString($secret, $stored);
        self::assertStringNotContainsString(strtolower($secret), strtolower($stored));
    }

    private static function signedIn(Client $client): User
    {
        $user = self::createUser(['ROLE_USER']);
        self::signIn($client);
        self::assertResponseStatusCodeSame(204);

        return $user;
    }

    private static function startTotp(Client $client): string
    {
        self::postJson($client, '/2fa/totp', ['password' => 'password']);
        self::assertResponseIsSuccessful();
        parse_str((string) parse_url($client->getResponse()->toArray()['otpauthUri'], \PHP_URL_QUERY), $query);

        return (string) $query['secret'];
    }
}
