<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Functional\Session;

use ApiPlatform\Test\Client;
use Lexik\Bundle\JWTAuthenticationBundle\Encoder\JWTEncoderInterface;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\Tests\Functional\User\UserTrait;

final class SessionLivenessTest extends FunctionalTestCase
{
    use UserTrait;

    public function test_a_jwt_whose_session_was_ended_is_refused_before_it_expires(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_USER']);
        $jwt = self::createToken($user);
        self::assertSame(200, self::meWith($client, $jwt));
        static::getContainer()->get('silverback.api_components.refresh_token.storage.doctrine')->expireAll(self::getEntityManager()->find(User::class, $user->getId()));
        static::rebootKernel();

        self::assertSame(401, self::meWith($client, $jwt));
    }

    public function test_a_jwt_with_no_session_is_refused(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_USER']);
        $encoder = static::getContainer()->get(JWTEncoderInterface::class);
        $payload = $encoder->decode(self::createToken($user));
        unset($payload['sid']);
        $jwt = static::getContainer()->get(JWTEncoderInterface::class)->encode($payload);
        static::rebootKernel();

        self::assertSame(401, self::meWith($client, $jwt));
    }

    public function test_signing_out_ends_the_jwt_as_well_as_its_refresh(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_USER']);
        $jwt = self::createToken($user);
        $client->getKernelBrowser()->setServerParameter('HTTP_AUTHORIZATION', 'Bearer ' . $jwt);
        $client->request('POST', '/logout');
        self::assertResponseIsSuccessful();

        self::assertSame(401, self::meWith($client, $jwt));
    }

    public function test_disabling_an_account_ends_its_jwts_at_once(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_USER']);
        $jwt = self::createToken($user);
        self::disableUser($user);

        self::assertSame(401, self::meWith($client, $jwt));
    }

    public function test_changing_your_password_keeps_this_session_and_ends_the_others(): void
    {
        $client = static::createClient();
        $password = self::generatedSecret();
        $user = self::createUser(['ROLE_USER'], password: $password);
        $other = self::createToken($user);
        $jwt = self::createToken($user);
        $client->getKernelBrowser()->setServerParameter('HTTP_AUTHORIZATION', 'Bearer ' . $jwt);

        self::requestJsonLd($client, 'PATCH', self::iriOf($user), ['oldPassword' => $password, 'plainPassword' => self::generatedSecret()]);
        self::assertResponseStatusCodeSame(200);

        self::assertSame(200, self::meWith($client, $jwt));
        self::assertSame(401, self::meWith($client, $other));
    }

    public function test_an_admin_changing_a_password_ends_every_session_of_that_user(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_USER'], 'target_user', 'target@example.com');
        $jwt = self::createToken($user);
        self::loginWithRoles($client, ['ROLE_SUPER_ADMIN'], 'admin_user', 'admin@example.com');

        self::requestJsonLd($client, 'PATCH', self::iriOf($user), ['plainPassword' => self::generatedSecret()]);
        self::assertResponseStatusCodeSame(200);

        self::assertSame(401, self::meWith($client, $jwt));
    }

    private static function meWith(Client $client, string $jwt): int
    {
        $client->getKernelBrowser()->getCookieJar()->clear();
        $client->getKernelBrowser()->setServerParameter('HTTP_AUTHORIZATION', 'Bearer ' . $jwt);

        return $client->request('GET', '/me')->getStatusCode();
    }
}
