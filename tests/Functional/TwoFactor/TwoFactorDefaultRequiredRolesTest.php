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

use PHPUnit\Framework\Attributes\DataProvider;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorCookies;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorPolicy;
use Silverback\ApiComponentsBundle\Security\Http\ProblemResponses;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuthenticationTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\CookieTrait;
use Symfony\Component\BrowserKit\Cookie;

final class TwoFactorDefaultRequiredRolesTest extends FunctionalTestCase
{
    use AuthenticationTrait;
    use CookieTrait;
    use TwoFactorTrait;

    public const array DEFAULT_KERNEL = ['bundleConfig' => ['two_factor' => ['required_roles' => TwoFactorPolicy::DEFAULT_REQUIRED_ROLES]]];

    /**
     * @return iterable<string, array{string}>
     */
    public static function adminRoles(): iterable
    {
        yield 'an editor' => ['ROLE_CMS_EDITOR'];
        yield 'a CMS admin' => ['ROLE_CMS_ADMIN'];
        yield 'a user admin' => ['ROLE_USER_ADMIN'];
        yield 'an admin' => ['ROLE_ADMIN'];
        yield 'a super admin' => ['ROLE_SUPER_ADMIN'];
    }

    #[DataProvider('adminRoles')]
    public function test_every_admin_type_account_must_set_up_two_factor_by_default(string $role): void
    {
        static::bootKernel(self::DEFAULT_KERNEL);
        $client = static::createClient();
        self::createUser([$role]);

        self::signIn($client);

        self::assertResponseStatusCodeSame(403);
        self::assertSame(ProblemResponses::ENROLMENT_REQUIRED, $client->getResponse()->toArray(false)['reason']);
        self::assertResponseHasNoCookie('api_components');
    }

    public function test_a_plain_user_signs_in_with_a_password_alone_by_default(): void
    {
        static::bootKernel(self::DEFAULT_KERNEL);
        $client = static::createClient();
        self::createUser(['ROLE_USER']);

        self::signIn($client);

        self::assertResponseStatusCodeSame(204);
    }

    public function test_an_empty_required_roles_list_lets_an_admin_sign_in_with_a_password_alone(): void
    {
        $client = static::createClient();
        self::createUser(['ROLE_SUPER_ADMIN']);

        self::signIn($client);

        self::assertResponseStatusCodeSame(204);
    }

    public function test_required_roles_that_are_not_enforced_let_an_admin_sign_in_with_a_password_alone(): void
    {
        static::bootKernel(['bundleConfig' => ['two_factor' => ['required_roles' => TwoFactorPolicy::DEFAULT_REQUIRED_ROLES, 'enforce_required_roles' => false]]]);
        $client = static::createClient();
        self::createUser(['ROLE_SUPER_ADMIN']);

        self::signIn($client);

        self::assertResponseStatusCodeSame(204);
        $client->request('GET', self::BASE . '/me');
        self::assertResponseIsSuccessful();
    }

    public function test_a_live_session_without_two_factor_is_asked_to_enrol_enrols_on_its_own_and_is_then_replaced(): void
    {
        static::bootKernel(self::DEFAULT_KERNEL);
        $client = static::createClient();
        self::loginWithRoles($client, ['ROLE_CMS_ADMIN']);
        $jwt = (string) self::browserCookie($client, 'api_components');

        $client->request('GET', self::BASE . '/_/pages');
        self::assertResponseStatusCodeSame(403);
        self::assertSame(ProblemResponses::ENROLMENT_REQUIRED, $client->getResponse()->toArray(false)['reason']);
        $client->request('GET', self::BASE . '/me');
        self::assertResponseStatusCodeSame(403);
        self::assertSame(ProblemResponses::ENROLMENT_REQUIRED, $client->getResponse()->toArray(false)['reason']);

        self::assertNull(self::browserCookie($client, TwoFactorCookies::ENROLMENT));
        $client->request('GET', self::BASE . '/2fa');
        self::assertResponseIsSuccessful();
        self::assertSame([false, true], [$client->getResponse()->toArray()['enabled'], $client->getResponse()->toArray()['required']]);
        self::postJson($client, '/2fa/totp', ['password' => 'password']);
        self::assertResponseIsSuccessful();
        parse_str((string) parse_url($client->getResponse()->toArray()['otpauthUri'], \PHP_URL_QUERY), $query);
        $secret = (string) $query['secret'];
        self::postJson($client, '/2fa/totp/confirm', ['code' => self::totpCode($secret)]);
        self::assertResponseIsSuccessful();
        self::assertCount(10, $client->getResponse()->toArray()['recoveryCodes']);

        $client->getKernelBrowser()->getCookieJar()->clear();
        $client->getKernelBrowser()->getCookieJar()->set(new Cookie('api_components', $jwt, null, '/', 'example.com', true));
        $client->request('GET', self::BASE . '/me');
        self::assertResponseStatusCodeSame(401);

        $client->getKernelBrowser()->getCookieJar()->clear();
        self::signIn($client);
        self::assertResponseStatusCodeSame(200);
        self::assertResponseHasNoCookie('api_components');
        self::postJson($client, '/2fa/verify', ['code' => self::totpCode($secret, 1)]);
        self::assertResponseStatusCodeSame(204);
        self::responseCookie('api_components');
        $client->request('GET', self::BASE . '/me');
        self::assertResponseIsSuccessful();
    }
}
