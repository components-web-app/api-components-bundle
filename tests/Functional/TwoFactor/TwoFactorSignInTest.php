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

use Lexik\Bundle\JWTAuthenticationBundle\Encoder\JWTEncoderInterface;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuthenticationTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\CookieTrait;
use Silverback\ApiComponentsBundle\TwoFactor\SignedTokens;
use Silverback\ApiComponentsBundle\TwoFactor\TwoFactorCookies;
use Silverback\ApiComponentsBundle\TwoFactor\TwoFactorResponses;
use Symfony\Component\BrowserKit\Cookie;

final class TwoFactorSignInTest extends FunctionalTestCase
{
    use AuthenticationTrait;
    use CookieTrait;
    use TwoFactorTrait;

    public function test_a_user_with_two_factor_gets_a_challenge_and_no_session(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_USER']);
        self::enableTotp($user);

        self::signIn($client);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['twoFactor' => ['methods' => ['totp', 'recovery']]], $client->getResponse()->toArray());
        self::assertResponseHasNoCookie('api_components');
        self::assertResponseHasNoCookie(self::mercureCookieName());
        self::assertResponseCookieAttributes(TwoFactorCookies::CHALLENGE, '/2fa', 'lax');
        self::assertSame(0, self::refreshSessions($user));
        self::assertStringContainsString('no-store', (string) $client->getResponse()->getHeaders(false)['cache-control'][0]);
    }

    public function test_a_user_without_two_factor_signs_in_as_before(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_USER']);

        self::signIn($client);

        self::assertResponseStatusCodeSame(204);
        self::responseCookie('api_components');
        self::responseCookie(self::mercureCookieName());
        self::assertResponseHasNoCookie(TwoFactorCookies::CHALLENGE);
        self::assertSame(1, self::refreshSessions($user));
    }

    public function test_the_challenge_cookie_lasts_five_minutes(): void
    {
        $client = static::createClient();
        self::enableTotp(self::createUser(['ROLE_USER']));

        self::signIn($client);

        $remaining = self::responseCookie(TwoFactorCookies::CHALLENGE)->getExpiresTime() - time();
        self::assertGreaterThan(295, $remaining);
        self::assertLessThanOrEqual(300, $remaining);
    }

    public function test_the_challenge_and_trusted_device_cookie_paths_follow_the_route_prefix(): void
    {
        static::bootKernel(['routePrefix' => '/_api']);
        $user = self::createUser(['ROLE_USER']);
        $cookies = static::getContainer()->get(TwoFactorCookies::class);

        self::assertSame('/_api/2fa', $cookies->challenge($user)->getPath());
        self::assertSame('/_api/2fa', $cookies->enrolment($user)->getPath());
        self::assertSame('/_api/login', $cookies->trustedDevice($user, 60)->getPath());
    }

    public function test_the_challenge_cookie_alone_signs_nobody_in(): void
    {
        $client = static::createClient();
        self::enableTotp(self::createUser(['ROLE_USER']));
        self::signIn($client);
        $challenge = self::responseCookie(TwoFactorCookies::CHALLENGE)->getValue();
        $client->getKernelBrowser()->getCookieJar()->clear();
        $client->getKernelBrowser()->getCookieJar()->set(new Cookie(TwoFactorCookies::CHALLENGE, $challenge, null, '/', 'example.com', true));

        $client->request('GET', self::BASE . '/me');

        self::assertResponseStatusCodeSame(401);
    }

    public function test_a_valid_code_issues_the_session_and_clears_the_challenge(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_USER']);
        $secret = self::enableTotp($user)['secret'];
        self::signIn($client);

        self::postJson($client, '/2fa/verify', ['code' => self::totpCode($secret)]);

        self::assertResponseStatusCodeSame(204);
        $jwt = self::responseCookie('api_components')->getValue();
        self::responseCookie(self::mercureCookieName());
        self::assertLessThan(time(), self::responseCookie(TwoFactorCookies::CHALLENGE)->getExpiresTime());
        self::assertSame(1, self::refreshSessions($user));
        self::assertTrue(static::getContainer()->get(JWTEncoderInterface::class)->decode($jwt)['tfa'] ?? false);
        $client->request('GET', self::BASE . '/me');
        self::assertResponseIsSuccessful();
    }

    public function test_a_code_one_step_either_side_is_accepted(): void
    {
        $client = static::createClient();
        $secret = self::enableTotp(self::createUser(['ROLE_USER']))['secret'];
        self::signIn($client);

        self::postJson($client, '/2fa/verify', ['code' => self::totpCode($secret, -1)]);

        self::assertResponseStatusCodeSame(204);
    }

    public function test_a_code_two_steps_away_is_refused(): void
    {
        $client = static::createClient();
        $secret = self::enableTotp(self::createUser(['ROLE_USER']))['secret'];
        self::signIn($client);

        self::postJson($client, '/2fa/verify', ['code' => self::totpCode($secret, 2)]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('code', $client->getResponse()->toArray(false)['violations'][0]['propertyPath']);
        self::assertSame('totp,recovery', $client->getResponse()->toArray(false)['violations'][0]['hint']);
    }

    public function test_a_used_code_is_refused(): void
    {
        $client = static::createClient();
        $secret = self::enableTotp(self::createUser(['ROLE_USER']))['secret'];
        $code = self::totpCode($secret, 1);
        self::signIn($client);
        self::postJson($client, '/2fa/verify', ['code' => $code]);
        self::assertResponseStatusCodeSame(204);
        $client->getKernelBrowser()->getCookieJar()->clear();
        self::signIn($client);

        self::postJson($client, '/2fa/verify', ['code' => $code]);

        self::assertResponseStatusCodeSame(422);
    }

    public function test_a_recovery_code_signs_in_once(): void
    {
        $client = static::createClient();
        $code = self::enableTotp(self::createUser(['ROLE_USER']))['recoveryCodes'][0];
        self::signIn($client);
        self::postJson($client, '/2fa/verify', ['code' => strtolower($code)]);
        self::assertResponseStatusCodeSame(204);
        $client->getKernelBrowser()->getCookieJar()->clear();
        self::signIn($client);

        self::postJson($client, '/2fa/verify', ['code' => $code]);

        self::assertResponseStatusCodeSame(422);
    }

    public function test_five_wrong_codes_are_limited_with_retry_after(): void
    {
        $client = static::createClient();
        self::enableTotp(self::createUser(['ROLE_USER'], 'limited_user', 'limited@example.com'));
        self::signIn($client, 'limited_user');
        for ($i = 0; $i < 5; ++$i) {
            self::postJson($client, '/2fa/verify', ['code' => 'WRONGCODE0']);
            self::assertResponseStatusCodeSame(422);
        }

        self::postJson($client, '/2fa/verify', ['code' => 'WRONGCODE0']);

        self::assertResponseStatusCodeSame(429);
        self::assertGreaterThan(0, (int) $client->getResponse()->getHeaders(false)['retry-after'][0]);
    }

    public function test_a_tampered_challenge_is_refused(): void
    {
        $client = static::createClient();
        $secret = self::enableTotp(self::createUser(['ROLE_USER']))['secret'];
        self::signIn($client);
        $challenge = self::responseCookie(TwoFactorCookies::CHALLENGE)->getValue();
        self::setChallengeCookie($client, $challenge . 'x');

        self::postJson($client, '/2fa/verify', ['code' => self::totpCode($secret)]);

        self::assertResponseStatusCodeSame(401);
    }

    public function test_a_token_issued_for_another_purpose_is_refused_as_a_challenge(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_USER']);
        $secret = self::enableTotp($user)['secret'];
        $token = static::getContainer()->get(SignedTokens::class)->issue(TwoFactorCookies::ENROLMENT, (string) $user->getId(), 300, ['s' => 1]);
        self::setChallengeCookie($client, $token);

        self::postJson($client, '/2fa/verify', ['code' => self::totpCode($secret)]);

        self::assertResponseStatusCodeSame(401);
    }

    public function test_no_challenge_is_refused(): void
    {
        $client = static::createClient();

        self::postJson($client, '/2fa/verify', ['code' => '123456']);

        self::assertResponseStatusCodeSame(401);
    }

    public function test_a_missing_code_names_the_methods(): void
    {
        $client = static::createClient();
        self::enableTotp(self::createUser(['ROLE_USER']));
        self::signIn($client);

        self::postJson($client, '/2fa/verify');

        self::assertResponseStatusCodeSame(422);
        self::assertSame(TwoFactorResponses::CODE_REQUIRED, $client->getResponse()->toArray(false)['violations'][0]['code']);
    }
}
