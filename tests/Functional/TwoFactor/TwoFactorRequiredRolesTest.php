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

use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuthenticationTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\CookieTrait;
use Silverback\ApiComponentsBundle\TwoFactor\SignedTokens;
use Silverback\ApiComponentsBundle\TwoFactor\TotpAuthenticator;
use Silverback\ApiComponentsBundle\TwoFactor\TwoFactorCookies;
use Silverback\ApiComponentsBundle\TwoFactor\TwoFactorResponses;
use Symfony\Component\BrowserKit\Cookie;

final class TwoFactorRequiredRolesTest extends FunctionalTestCase
{
    use AuthenticationTrait;
    use CookieTrait;
    use TwoFactorTrait;

    private const array REQUIRED = ['bundleConfig' => ['two_factor' => ['required_roles' => ['ROLE_CMS_ADMIN']]]];

    public function test_an_unenrolled_required_user_gets_a_403_and_an_enrolment_cookie(): void
    {
        static::bootKernel(self::REQUIRED);
        $client = static::createClient();
        $user = self::createUser(['ROLE_ADMIN']);

        self::signIn($client);

        self::assertResponseStatusCodeSame(403);
        self::assertSame(TwoFactorResponses::ENROLMENT_REQUIRED, $client->getResponse()->toArray(false)['reason']);
        self::assertResponseHasNoCookie('api_components');
        self::assertResponseCookieAttributes(TwoFactorCookies::ENROLMENT, '/2fa', 'lax');
        self::assertSame(0, self::refreshSessions($user));
    }

    public function test_a_user_outside_the_required_roles_signs_in_as_before(): void
    {
        static::bootKernel(self::REQUIRED);
        $client = static::createClient();
        self::createUser(['ROLE_USER']);

        self::signIn($client);

        self::assertResponseStatusCodeSame(204);
    }

    public function test_the_enrolment_cookie_stands_for_the_password_and_reaches_only_enrolment(): void
    {
        static::bootKernel(self::REQUIRED);
        $client = static::createClient();
        $user = self::createUser(['ROLE_ADMIN']);
        self::signIn($client);

        $client->request('GET', self::BASE . '/me');
        self::assertResponseStatusCodeSame(401);
        self::postJson($client, '/2fa/disable', ['password' => 'password']);
        self::assertResponseStatusCodeSame(401);

        self::postJson($client, '/2fa/totp');
        self::assertResponseIsSuccessful();
        parse_str((string) parse_url($client->getResponse()->toArray()['otpauthUri'], \PHP_URL_QUERY), $query);
        self::postJson($client, '/2fa/totp/confirm', ['code' => TotpAuthenticator::codeAt((string) $query['secret'], time())]);

        self::assertResponseIsSuccessful();
        self::assertCount(10, $client->getResponse()->toArray()['recoveryCodes']);
        self::responseCookie('api_components');
        self::assertLessThan(time(), self::responseCookie(TwoFactorCookies::ENROLMENT)->getExpiresTime());
        self::assertSame(1, self::refreshSessions($user));
        $client->request('GET', self::BASE . '/me');
        self::assertResponseIsSuccessful();
    }

    public function test_an_enrolment_cookie_for_another_purpose_is_refused(): void
    {
        static::bootKernel(self::REQUIRED);
        $client = static::createClient();
        $user = self::createUser(['ROLE_ADMIN']);
        $token = static::getContainer()->get(SignedTokens::class)->issue(TwoFactorCookies::CHALLENGE, (string) $user->getId(), 300, ['s' => 0]);
        $client->getKernelBrowser()->getCookieJar()->set(new Cookie(TwoFactorCookies::ENROLMENT, $token, null, '/2fa', 'example.com', true));

        self::postJson($client, '/2fa/totp');

        self::assertResponseStatusCodeSame(401);
    }

    public function test_a_session_without_the_second_factor_is_refused_everywhere_but_enrolment(): void
    {
        static::bootKernel(self::REQUIRED);
        $client = static::createClient();
        self::loginWithRoles($client, ['ROLE_ADMIN']);

        $client->request('GET', self::BASE . '/me');
        self::assertResponseStatusCodeSame(403);
        self::assertSame(TwoFactorResponses::ENROLMENT_REQUIRED, $client->getResponse()->toArray(false)['reason']);
        $client->request('GET', self::BASE . '/_/pages');
        self::assertResponseStatusCodeSame(403);

        $client->request('GET', self::BASE . '/2fa');
        self::assertResponseIsSuccessful();
        self::assertTrue($client->getResponse()->toArray()['required']);
        self::postJson($client, '/2fa/totp', ['password' => 'password']);
        self::assertResponseIsSuccessful();
    }

    public function test_logout_still_works_for_a_session_without_the_second_factor(): void
    {
        static::bootKernel(self::REQUIRED);
        $client = static::createClient();
        self::loginWithRoles($client, ['ROLE_ADMIN']);

        $client->request('POST', self::BASE . '/logout');

        self::assertResponseIsSuccessful();
    }

    public function test_a_required_user_cannot_turn_two_factor_off(): void
    {
        static::bootKernel(self::REQUIRED);
        $client = static::createClient();
        $secret = self::enableTotp(self::createUser(['ROLE_ADMIN']))['secret'];
        self::signIn($client);
        self::postJson($client, '/2fa/verify', ['code' => self::totpCode($secret)]);
        self::assertResponseStatusCodeSame(204);

        self::postJson($client, '/2fa/disable', ['password' => 'password', 'code' => self::totpCode($secret, 1)]);

        self::assertResponseStatusCodeSame(403);
        self::assertSame(TwoFactorResponses::REQUIRED, $client->getResponse()->toArray(false)['reason']);
    }
}
