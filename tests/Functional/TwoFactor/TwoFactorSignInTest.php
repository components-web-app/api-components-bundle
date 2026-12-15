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
use Silverback\ApiComponentsBundle\Command\UserResetTwoFactorCommand;
use Silverback\ApiComponentsBundle\Entity\Security\AttemptCount;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\FailedCodeLimiter;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\SignedTokens;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorCookies;
use Silverback\ApiComponentsBundle\Mcp\SignIn\SignInRouteLoader;
use Silverback\ApiComponentsBundle\Security\Http\ProblemResponses;
use Silverback\ApiComponentsBundle\Security\RequestLimiter;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuthenticationTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ConsoleTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\CookieTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\EmailTrait;
use Symfony\Component\BrowserKit\Cookie;

final class TwoFactorSignInTest extends FunctionalTestCase
{
    use AuthenticationTrait;
    use ConsoleTrait;
    use CookieTrait;
    use EmailTrait;
    use TwoFactorTrait;

    public function test_a_user_with_two_factor_gets_a_challenge_and_no_session(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_USER']);
        self::enableTotp($user);

        self::signIn($client);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['twoFactor' => ['methods' => ['totp', 'recovery'], 'trustedDeviceDays' => 30]], $client->getResponse()->toArray());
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
        self::assertSame(['/_api/login', '/_api/sso/'], array_map(static fn ($cookie): string => $cookie->getPath(), $cookies->trustedDevices($user, 60)));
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
        self::assertSame(['methods' => ['totp', 'recovery']], $client->getResponse()->toArray(false)['violations'][0]['payload']);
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

    public function test_five_wrong_codes_are_limited_with_retry_after_on_a_site_without_assistant_sign_in(): void
    {
        $client = static::createClient();
        self::assertFalse(static::getContainer()->getParameter(SignInRouteLoader::ENABLED_PARAMETER));
        $user = self::createUser(['ROLE_USER'], 'limited_user', 'limited@example.com');
        self::enableTotp($user);
        self::signIn($client, 'limited_user');
        for ($i = 0; $i < 5; ++$i) {
            self::postJson($client, '/2fa/verify', ['code' => 'WRONGCODE0']);
            self::assertResponseStatusCodeSame(422);
        }

        self::postJson($client, '/2fa/verify', ['code' => 'WRONGCODE0']);

        self::assertResponseStatusCodeSame(429);
        self::assertEqualsWithDelta(900, (int) $client->getResponse()->getHeaders(false)['retry-after'][0], 5);
        $manager = static::getEntityManager();
        $table = $manager->getClassMetadata(AttemptCount::class)->getTableName();
        self::assertSame('_acb_attempt_counter', $table);
        self::assertSame(5, self::storedAttempts(FailedCodeLimiter::USER_KEY_PREFIX . $user->getId()));
    }

    public function test_twenty_wrong_codes_in_a_day_block_every_code_until_the_day_ends_and_email_the_user_once(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_USER'], 'blocked_user', 'blocked@example.com');
        $enabled = self::enableTotp($user);
        self::spendAttempts(FailedCodeLimiter::DAY_KEY_PREFIX . $user->getId(), 19, FailedCodeLimiter::DAY_WINDOW_SECONDS);
        self::signIn($client, 'blocked_user');

        self::postJson($client, '/2fa/verify', ['code' => 'WRONGCODE0']);
        self::assertResponseStatusCodeSame(422);
        $email = self::assertOneTemplatedEmailSentTo('blocked@example.com');
        self::assertSame('Two-factor sign-in has been blocked', $email->getSubject());
        $until = $email->getContext()['blocked_until']->format(\DATE_RFC3339);
        self::assertEqualsWithDelta(time() + 86400, strtotime($until), 5);

        foreach ([self::totpCode($enabled['secret']), $enabled['recoveryCodes'][0], 'WRONGCODE0'] as $code) {
            self::postJson($client, '/2fa/verify', ['code' => $code]);
            $body = self::assertTwoFactorLimit($client, 'two_factor_locked', 86400);
            self::assertSame($until, $body['until']);
            self::assertSame(FailedCodeLimiter::BLOCKED_MESSAGE, $body['detail']);
            self::assertSame([], self::sentTemplatedEmails());
        }
    }

    public function test_five_wrong_codes_in_fifteen_minutes_say_so_without_an_until(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_USER'], 'limited_user', 'limited@example.com');
        self::enableTotp($user);
        self::spendAttempts(FailedCodeLimiter::USER_KEY_PREFIX . $user->getId(), 5, FailedCodeLimiter::USER_WINDOW_SECONDS);
        self::signIn($client, 'limited_user');

        self::postJson($client, '/2fa/verify', ['code' => 'WRONGCODE0']);

        self::assertArrayNotHasKey('until', self::assertTwoFactorLimit($client, 'too_many_attempts', 900));
    }

    public function test_thirty_wrong_codes_a_minute_from_one_network_say_so(): void
    {
        $client = static::createClient();
        self::enableTotp(self::createUser(['ROLE_USER'], 'limited_user', 'limited@example.com'));
        self::signIn($client, 'limited_user');
        $remoteAddress = $client->getKernelBrowser()->getServerParameter('REMOTE_ADDR');
        self::spendAttempts(FailedCodeLimiter::NETWORK_KEY_PREFIX . RequestLimiter::network($remoteAddress), 30, FailedCodeLimiter::NETWORK_WINDOW_SECONDS);

        self::postJson($client, '/2fa/verify', ['code' => 'WRONGCODE0']);

        self::assertArrayNotHasKey('until', self::assertTwoFactorLimit($client, 'too_many_requests', 60));
    }

    public function test_an_admin_reset_lifts_the_wrong_code_limits(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_USER'], 'blocked_user', 'blocked@example.com');
        self::enableTotp($user);
        self::spendAttempts(FailedCodeLimiter::USER_KEY_PREFIX . $user->getId(), 5, FailedCodeLimiter::USER_WINDOW_SECONDS);
        self::spendAttempts(FailedCodeLimiter::DAY_KEY_PREFIX . $user->getId(), 20, FailedCodeLimiter::DAY_WINDOW_SECONDS);
        self::addBearerToken($client, self::createUser(['ROLE_USER_ADMIN'], 'user_admin', 'user_admin@example.com'));

        self::postJson($client, '/2fa/reset/' . $user->getId());

        self::assertResponseStatusCodeSame(204);
        self::assertSame(0, self::wrongCodeCounts($user));
    }

    public function test_the_console_reset_lifts_the_wrong_code_limits(): void
    {
        $user = self::createUser(['ROLE_USER'], 'blocked_user', 'blocked@example.com');
        self::enableTotp($user);
        self::spendAttempts(FailedCodeLimiter::USER_KEY_PREFIX . $user->getId(), 5, FailedCodeLimiter::USER_WINDOW_SECONDS);
        self::spendAttempts(FailedCodeLimiter::DAY_KEY_PREFIX . $user->getId(), 20, FailedCodeLimiter::DAY_WINDOW_SECONDS);

        self::assertSame(0, self::runConsoleCommand(UserResetTwoFactorCommand::NAME, ['username' => 'blocked_user'])->getStatusCode());

        self::assertSame(0, self::wrongCodeCounts($user));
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
        self::assertSame(ProblemResponses::CODE_REQUIRED, $client->getResponse()->toArray(false)['violations'][0]['code']);
    }
}
