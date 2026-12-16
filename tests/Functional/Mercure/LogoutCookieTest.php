<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Functional\Mercure;

use Cwa\ApiBundle\Tests\Functional\FunctionalTestCase;
use Cwa\ApiBundle\Tests\Functional\Trait\ApiRequestTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\AuthenticationTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\CookieTrait;

final class LogoutCookieTest extends FunctionalTestCase
{
    use ApiRequestTrait;
    use AuthenticationTrait;
    use CookieTrait;

    public function test_logout_expires_the_subscriber_cookie_of_a_cross_site_front_end_with_the_samesite_it_was_set_with(): void
    {
        static::bootKernel(['bundleConfig' => ['mercure' => ['cookie' => ['samesite' => 'none']]]]);
        $client = static::createClient();
        self::createUser(['ROLE_ADMIN'], 'admin', 'admin@example.com', 'admin-password');
        self::requestJsonLd($client, 'POST', '/login', ['username' => 'admin', 'password' => 'admin-password']);
        self::assertResponseCookieAttributes(self::mercureCookieName(), '/.well-known/mercure', 'none');

        $client->request('POST', '/logout');

        self::assertMercureCookieCleared();
        self::assertResponseCookieAttributes(self::mercureCookieName(), '/.well-known/mercure', 'none');
    }
}
