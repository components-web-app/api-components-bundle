<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Functional\Session;

use ApiPlatform\Test\Client;
use Cwa\ApiBundle\Tests\Functional\FunctionalTestCase;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\User;
use Cwa\ApiBundle\Tests\Functional\Trait\AuthenticationTrait;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use Symfony\Component\BrowserKit\Cookie;

final class WorkerUserTest extends FunctionalTestCase
{
    use AuthenticationTrait;

    public function test_a_users_changed_roles_apply_to_the_next_request_through_the_same_kernel(): void
    {
        $client = static::createClient();
        $user = static::createUser(['ROLE_CMS_ADMIN']);
        $client->disableReboot();
        self::signInWith($client, $user);
        $client->request('GET', '/_/version');
        self::assertResponseStatusCodeSame(200);

        $stored = static::getEntityManager()->find(User::class, $user->getId());
        $stored?->setRoles(['ROLE_USER']);
        static::getEntityManager()->flush();
        self::signInWith($client, $stored);
        $client->request('GET', '/_/version');

        self::assertResponseStatusCodeSame(403);
    }

    public function test_a_user_created_with_a_username_another_user_had_is_signed_in_as_themself_through_the_same_kernel(): void
    {
        $client = static::createClient();
        $first = static::createUser(['ROLE_USER']);
        $client->disableReboot();
        self::signInWith($client, $first);
        $client->request('GET', '/me');
        self::assertResponseStatusCodeSame(200);

        $manager = static::getEntityManager();
        $manager->remove($manager->find(User::class, $first->getId()));
        $manager->flush();
        $manager->clear();
        $second = static::createUser(['ROLE_USER']);
        self::signInWith($client, $second);
        $response = $client->request('GET', '/me');

        self::assertResponseStatusCodeSame(200);
        self::assertStringContainsString((string) $second->getId(), $response->toArray()['@id']);
    }

    private static function signInWith(Client $client, ?User $user): void
    {
        self::assertNotNull($user);
        $client->getKernelBrowser()->getCookieJar()->set(new Cookie('api_components', static::getContainer()->get(JWTTokenManagerInterface::class)->create($user)));
    }
}
