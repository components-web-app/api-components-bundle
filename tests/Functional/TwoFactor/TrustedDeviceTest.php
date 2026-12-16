<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Functional\TwoFactor;

use ApiPlatform\Test\Client;
use Cwa\ApiBundle\Helper\TwoFactor\TwoFactorCookies;
use Cwa\ApiBundle\Tests\Functional\FunctionalTestCase;
use Cwa\ApiBundle\Tests\Functional\Trait\AuthenticationTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\CookieTrait;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class TrustedDeviceTest extends FunctionalTestCase
{
    use AuthenticationTrait;
    use CookieTrait;
    use TwoFactorTrait;

    public function test_a_trusted_browser_skips_the_second_factor(): void
    {
        $client = static::createClient();
        self::trust($client, self::enableTotp(self::createUser(['ROLE_USER']))['secret']);
        $cookie = self::responseCookie(TwoFactorCookies::TRUSTED_DEVICE);
        self::assertSame('/login', $cookie->getPath());
        self::assertTrue($cookie->isSecure());
        self::assertTrue($cookie->isHttpOnly());
        self::assertEqualsWithDelta(time() + 30 * 86400, $cookie->getExpiresTime(), 5);

        self::signIn($client);

        self::assertResponseStatusCodeSame(204);
        self::responseCookie('api_components');
    }

    public function test_the_trusted_browser_cookie_goes_only_to_the_login_and_provider_sign_in_paths(): void
    {
        $client = static::createClient();
        self::trust($client, self::enableTotp(self::createUser(['ROLE_USER']))['secret']);
        $cookiePaths = [];
        foreach (self::getClient()->getResponse()->headers->getCookies() as $cookie) {
            if (TwoFactorCookies::TRUSTED_DEVICE === $cookie->getName()) {
                $cookiePaths[] = $cookie->getPath();
            }
        }

        $sent = static fn (string $path): bool => [] !== array_filter($cookiePaths, static fn (string $cookiePath): bool => $path === $cookiePath || (str_starts_with($path, $cookiePath) && (str_ends_with($cookiePath, '/') || '/' === $path[\strlen($cookiePath)])));

        self::assertSame(
            ['/login' => true, '/sso/google/callback' => true, '/sso/google/start' => true, '/' => false, '/me' => false, '/2fa/verify' => false, '/2fa' => false, '/token/refresh' => false, '/_/pages' => false, '/loginx' => false, '/ssox/' => false],
            array_combine($paths = ['/login', '/sso/google/callback', '/sso/google/start', '/', '/me', '/2fa/verify', '/2fa', '/token/refresh', '/_/pages', '/loginx', '/ssox/'], array_map($sent, $paths)),
        );
    }

    public function test_the_lifetime_is_configurable(): void
    {
        static::bootKernel(['bundleConfig' => ['two_factor' => ['trusted_device' => ['lifetime_days' => 7]]]]);
        $client = static::createClient();

        $secret = self::enableTotp(self::createUser(['ROLE_USER']))['secret'];
        self::signIn($client);
        self::assertSame(['twoFactor' => ['methods' => ['totp', 'recovery'], 'trustedDeviceDays' => 7]], $client->getResponse()->toArray());

        $before = time();
        self::postJson($client, '/2fa/verify', ['code' => self::totpCode($secret), 'trustDevice' => true]);
        $after = time();

        $expires = self::responseCookie(TwoFactorCookies::TRUSTED_DEVICE)->getExpiresTime();
        self::assertGreaterThanOrEqual($before + 7 * 86400, $expires);
        self::assertLessThanOrEqual($after + 7 * 86400, $expires);
    }

    public function test_a_browser_is_trusted_only_when_asked(): void
    {
        $client = static::createClient();
        $secret = self::enableTotp(self::createUser(['ROLE_USER']))['secret'];
        self::signIn($client);

        self::postJson($client, '/2fa/verify', ['code' => self::totpCode($secret)]);

        self::assertResponseStatusCodeSame(204);
        self::assertResponseHasNoCookie(TwoFactorCookies::TRUSTED_DEVICE);
    }

    public function test_a_site_can_turn_trusted_browsers_off(): void
    {
        static::bootKernel(['bundleConfig' => ['two_factor' => ['trusted_device' => ['enabled' => false]]]]);
        $client = static::createClient();
        $secret = self::enableTotp(self::createUser(['ROLE_USER']))['secret'];
        self::signIn($client);
        self::assertSame(['twoFactor' => ['methods' => ['totp', 'recovery']]], $client->getResponse()->toArray());

        self::postJson($client, '/2fa/verify', ['code' => self::totpCode($secret), 'trustDevice' => true]);

        self::assertResponseStatusCodeSame(204);
        self::assertResponseHasNoCookie(TwoFactorCookies::TRUSTED_DEVICE);
    }

    public function test_a_required_user_cannot_trust_a_browser_unless_the_site_allows_it(): void
    {
        static::bootKernel(['bundleConfig' => ['two_factor' => ['required_roles' => ['ROLE_CMS_ADMIN']]]]);
        $client = static::createClient();
        $secret = self::enableTotp(self::createUser(['ROLE_ADMIN']))['secret'];
        self::signIn($client);
        self::assertSame(['twoFactor' => ['methods' => ['totp', 'recovery']]], $client->getResponse()->toArray());

        self::postJson($client, '/2fa/verify', ['code' => self::totpCode($secret), 'trustDevice' => true]);

        self::assertResponseStatusCodeSame(204);
        self::assertResponseHasNoCookie(TwoFactorCookies::TRUSTED_DEVICE);
    }

    public function test_a_site_can_let_required_users_trust_a_browser(): void
    {
        static::bootKernel(['bundleConfig' => ['two_factor' => ['required_roles' => ['ROLE_CMS_ADMIN'], 'trusted_device' => ['required_roles' => true]]]]);
        $client = static::createClient();

        self::trust($client, self::enableTotp(self::createUser(['ROLE_ADMIN']))['secret']);

        self::responseCookie(TwoFactorCookies::TRUSTED_DEVICE);
    }

    public function test_a_password_change_revokes_every_trusted_browser(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_USER']);
        self::trust($client, self::enableTotp($user)['secret']);
        $managed = self::reloadUser($user);
        $managed->setPassword(static::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($managed, 'new-password'));
        static::getEntityManager()->flush();
        static::rebootKernel();

        self::signIn($client, 'new_user', 'new-password');

        self::assertResponseStatusCodeSame(200);
    }

    public function test_setting_two_factor_up_again_revokes_every_trusted_browser(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_USER']);
        self::trust($client, self::enableTotp($user)['secret']);
        self::enableTotp($user);

        self::signIn($client);

        self::assertResponseStatusCodeSame(200);
    }

    public function test_a_tampered_trusted_device_cookie_is_ignored(): void
    {
        $client = static::createClient();
        self::trust($client, self::enableTotp(self::createUser(['ROLE_USER']))['secret']);
        $jar = $client->getKernelBrowser()->getCookieJar();
        $stored = array_filter($jar->all(), static fn (Cookie $cookie): bool => TwoFactorCookies::TRUSTED_DEVICE === $cookie->getName());
        self::assertNotSame([], $stored);
        foreach ($stored as $cookie) {
            $value = $cookie->getValue();
            $last = \strlen($value) - 1;
            $value[$last] = 'A' === $value[$last] ? 'B' : 'A';
            $jar->set(new Cookie(TwoFactorCookies::TRUSTED_DEVICE, $value, null, $cookie->getPath(), $cookie->getDomain(), true));
            self::assertNotSame($cookie->getValue(), $jar->get(TwoFactorCookies::TRUSTED_DEVICE, $cookie->getPath(), $cookie->getDomain())?->getValue());
        }
        self::assertCount(\count($stored), array_filter($jar->all(), static fn (Cookie $cookie): bool => TwoFactorCookies::TRUSTED_DEVICE === $cookie->getName()));

        self::signIn($client);

        self::assertResponseStatusCodeSame(200);
    }

    private static function trust(Client $client, string $secret): void
    {
        self::signIn($client);
        self::assertResponseStatusCodeSame(200);
        self::postJson($client, '/2fa/verify', ['code' => self::totpCode($secret), 'trustDevice' => true]);
        self::assertResponseStatusCodeSame(204);
    }
}
