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
use Lexik\Bundle\JWTAuthenticationBundle\Encoder\JWTEncoderInterface;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorProof;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\Tests\Functional\User\UserTrait;
use Symfony\Component\BrowserKit\Cookie;

final class SessionCookieGuardTest extends FunctionalTestCase
{
    use TwoFactorTrait;
    use UserTrait;

    public function test_a_session_cookie_without_the_second_factor_is_never_issued_to_a_user_with_two_factor(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_USER']);
        self::enableTotp($user);
        self::createRefreshToken($user);
        self::setExpiredSessionCookie($client, $user, false);

        self::requestJsonLd($client, 'GET', '/me');

        self::assertResponseStatusCodeSame(401);
        self::assertJwtCookieCleared();
        self::assertNotContains(self::mercureCookieName(), array_map(static fn ($cookie): string => $cookie->getName(), $client->getKernelBrowser()->getResponse()->headers->getCookies()));
    }

    public function test_a_session_cookie_with_the_second_factor_is_issued(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_USER']);
        self::enableTotp($user);
        self::createRefreshToken($user);
        self::setExpiredSessionCookie($client, $user, true);

        self::requestJsonLd($client, 'GET', '/me');

        self::assertResponseStatusCodeSame(200);
        self::assertNotSame('x.x.x', self::responseCookie('api_components')?->getValue());
    }

    private static function setExpiredSessionCookie(Client $client, User $user, bool $isTwoFactorProven): void
    {
        $token = static::getContainer()->get(JWTEncoderInterface::class)->encode([
            'exp' => (new \DateTime('-1 second'))->getTimestamp(),
            'username' => $user->getUsername(),
            'sid' => self::sessionIdOf($user),
        ] + ($isTwoFactorProven ? [TwoFactorProof::CLAIM => true] : []));
        static::rebootKernel();
        $client->getKernelBrowser()->getCookieJar()->set(new Cookie('api_components', $token));
    }
}
