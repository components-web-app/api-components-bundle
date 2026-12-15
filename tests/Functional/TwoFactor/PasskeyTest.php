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
use Silverback\ApiComponentsBundle\Helper\TwoFactor\FailedCodeLimiter;
use Silverback\ApiComponentsBundle\Security\Http\ProblemResponses;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ApiRequestTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuthenticationTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\CookieTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ResourceTrait;
use Silverback\ApiComponentsBundle\Tests\Helper\TwoFactor\SoftwareAuthenticator;

final class PasskeyTest extends FunctionalTestCase
{
    use ApiRequestTrait;
    use AuthenticationTrait;
    use CookieTrait;
    use ResourceTrait;
    use TwoFactorTrait;

    private const string FRONT_END = 'https://app.example.com';

    public function test_a_passkey_added_with_the_password_and_a_code_signs_in_from_the_front_end_origin(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_USER']);
        $secret = self::enableTotp($user)['secret'];
        self::signInWithCode($client, $secret);
        $authenticator = new SoftwareAuthenticator();

        $id = self::addPasskey($client, $authenticator, $secret);
        $client->request('GET', self::BASE . '/2fa');
        self::assertSame(['totp', 'passkey', 'recovery'], $client->getResponse()->toArray()['methods']);
        self::assertSame([$id], array_column($client->getResponse()->toArray()['passkeys'], 'id'));

        $client->getKernelBrowser()->getCookieJar()->clear();
        self::signIn($client);
        self::assertSame(['totp', 'passkey', 'recovery'], $client->getResponse()->toArray()['twoFactor']['methods']);
        self::postJson($client, '/2fa/passkey_options');
        self::assertResponseIsSuccessful();
        $options = $client->getResponse()->toArray();
        self::assertSame('example.com', $options['rpId']);

        self::postJson($client, '/2fa/verify', ['code' => $authenticator->assert($options, self::FRONT_END, (string) $user->getId())]);

        self::assertResponseStatusCodeSame(204);
        self::responseCookie('api_components');
    }

    public function test_adding_a_passkey_needs_the_password_and_a_second_factor(): void
    {
        $client = static::createClient();
        $secret = self::enableTotp(self::createUser(['ROLE_USER']))['secret'];
        self::signInWithCode($client, $secret);

        self::postJson($client, '/2fa/passkeys/options', ['password' => 'password']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('code', $client->getResponse()->toArray(false)['violations'][0]['propertyPath']);
        self::postJson($client, '/2fa/passkeys/options', ['code' => self::totpCode($secret, 1)]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('password', $client->getResponse()->toArray(false)['violations'][0]['propertyPath']);
        self::postJson($client, '/2fa/passkeys', ['name' => 'Laptop', 'credential' => (new SoftwareAuthenticator())->register(['challenge' => 'AAAA', 'rp' => ['id' => 'example.com']], self::FRONT_END)]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('credential', $client->getResponse()->toArray(false)['violations'][0]['propertyPath']);
    }

    public function test_removing_a_passkey_needs_the_password_and_a_second_factor(): void
    {
        $client = static::createClient();
        $enabled = self::enableTotp(self::createUser(['ROLE_USER']));
        $secret = $enabled['secret'];
        self::signInWithCode($client, $secret);
        $id = self::addPasskey($client, new SoftwareAuthenticator(), $secret);

        self::postJson($client, '/2fa/passkeys/' . $id . '/delete', ['password' => 'password']);
        self::assertResponseStatusCodeSame(422);

        self::postJson($client, '/2fa/passkeys/' . $id . '/delete', ['password' => 'password', 'code' => $enabled['recoveryCodes'][0]]);
        self::assertResponseStatusCodeSame(204);
        $client->request('GET', self::BASE . '/2fa');
        self::assertSame([], $client->getResponse()->toArray()['passkeys']);
    }

    public function test_a_passkey_stands_as_a_step_up(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_USER']);
        $secret = self::enableTotp($user)['secret'];
        self::signInWithCode($client, $secret);
        $authenticator = new SoftwareAuthenticator();
        self::addPasskey($client, $authenticator, $secret);
        self::postJson($client, '/2fa/passkey_options');
        $assertion = $authenticator->assert($client->getResponse()->toArray(), self::FRONT_END, (string) $user->getId());

        self::requestJsonLd($client, 'PATCH', self::BASE . self::iriOf(self::reloadUser($user)), ['newEmailAddress' => 'changed@example.com', 'oldPassword' => 'password', ProblemResponses::CODE_PROPERTY => $assertion]);

        self::assertResponseIsSuccessful();
    }

    public function test_a_passkey_is_refused_at_sign_in_and_as_a_step_up_once_codes_are_blocked_for_the_day(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_USER']);
        $secret = self::enableTotp($user)['secret'];
        self::signInWithCode($client, $secret);
        $authenticator = new SoftwareAuthenticator();
        self::addPasskey($client, $authenticator, $secret);
        self::spendAttempts(FailedCodeLimiter::DAY_KEY_PREFIX . $user->getId(), 20, FailedCodeLimiter::DAY_WINDOW_SECONDS);

        self::postJson($client, '/2fa/passkey_options');
        $assertion = $authenticator->assert($client->getResponse()->toArray(), self::FRONT_END, (string) $user->getId());
        self::requestJsonLd($client, 'PATCH', self::BASE . self::iriOf(self::reloadUser($user)), ['newEmailAddress' => 'changed@example.com', 'oldPassword' => 'password', ProblemResponses::CODE_PROPERTY => $assertion]);
        self::assertTwoFactorLimit($client, 'two_factor_locked', 86400);
        self::assertNull(self::reloadUser($user)->getNewEmailAddress());

        $client->getKernelBrowser()->getCookieJar()->clear();
        self::signIn($client);
        self::postJson($client, '/2fa/passkey_options');
        self::postJson($client, '/2fa/verify', ['code' => $authenticator->assert($client->getResponse()->toArray(), self::FRONT_END, (string) $user->getId())]);
        self::assertTwoFactorLimit($client, 'two_factor_locked', 86400);
    }

    public function test_sign_in_options_are_refused_without_a_challenge_or_a_session(): void
    {
        $client = static::createClient();

        self::postJson($client, '/2fa/passkey_options');

        self::assertResponseStatusCodeSame(401);
    }

    private static function addPasskey(Client $client, SoftwareAuthenticator $authenticator, string $secret): string
    {
        self::postJson($client, '/2fa/passkeys/options', ['password' => 'password', 'code' => self::totpCode($secret, 1)]);
        self::assertResponseIsSuccessful();
        self::postJson($client, '/2fa/passkeys', ['name' => 'Laptop', 'credential' => $authenticator->register($client->getResponse()->toArray(), self::FRONT_END)]);
        self::assertResponseStatusCodeSame(201);

        return $client->getResponse()->toArray()['id'];
    }
}
