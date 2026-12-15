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

use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLog;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuditLogTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\User\UserTrait;

final class SignOutEverywhereTest extends FunctionalTestCase
{
    use AuditLogTrait;
    use UserTrait;

    public function test_signing_out_everywhere_ends_every_session_including_this_one_and_clears_its_cookies(): void
    {
        $client = static::createClient();
        $user = self::loginWithRoles($client, ['ROLE_USER']);
        $other = self::createToken($user);
        $stamp = self::reload($user)->getTwoFactorStamp();

        $client->request('POST', '/me/sign_out_everywhere');

        self::assertResponseStatusCodeSame(204);
        self::assertStringContainsString('no-store', (string) $client->getResponse()->getHeaders(false)['cache-control'][0]);
        self::assertJwtCookieCleared();
        self::assertMercureCookieCleared();
        self::assertAllRefreshTokensExpired($user);
        self::assertSame($stamp + 1, self::reload($user)->getTwoFactorStamp());
        self::assertSame(401, $client->request('GET', '/me')->getStatusCode());
        $client->getKernelBrowser()->getCookieJar()->clear();
        $client->getKernelBrowser()->setServerParameter('HTTP_AUTHORIZATION', 'Bearer ' . $other);
        self::assertSame(401, $client->request('GET', '/me')->getStatusCode());
        $row = self::assertOneAuditRow(AuditLog::SIGN_OUT_EVERYWHERE);
        self::assertSame([self::iriOf($user), strtolower((string) $user->getId())], [$row['target_iri'], $row['actor_id']]);
    }

    public function test_a_cross_site_sign_out_everywhere_must_send_json(): void
    {
        $client = static::createClient();
        $user = self::loginWithRoles($client, ['ROLE_USER']);

        $client->request('POST', '/me/sign_out_everywhere', ['headers' => ['Sec-Fetch-Site' => 'cross-site', 'Content-Type' => 'text/plain']]);

        self::assertResponseStatusCodeSame(403);
        self::assertRefreshTokenExpired($user, false);
        self::assertSame([], self::auditRows(AuditLog::SIGN_OUT_EVERYWHERE));
    }

    public function test_signing_out_everywhere_needs_a_signed_in_user(): void
    {
        $client = static::createClient();

        $client->request('POST', '/me/sign_out_everywhere');

        self::assertResponseStatusCodeSame(401);
    }

    public function test_a_user_admin_signs_out_another_user_everywhere_and_keeps_their_own_session(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_USER'], 'target_user', 'target@example.com');
        $jwt = self::createToken($user);
        $admin = self::loginWithRoles($client, ['ROLE_USER_ADMIN'], 'admin_user', 'admin@example.com');

        $client->request('POST', '/users/' . $user->getId() . '/sign_out_everywhere');

        self::assertResponseStatusCodeSame(204);
        self::assertAllRefreshTokensExpired($user);
        self::assertSame(200, $client->request('GET', '/me')->getStatusCode());
        $client->getKernelBrowser()->getCookieJar()->clear();
        $client->getKernelBrowser()->setServerParameter('HTTP_AUTHORIZATION', 'Bearer ' . $jwt);
        self::assertSame(401, $client->request('GET', '/me')->getStatusCode());
        $row = self::assertOneAuditRow(AuditLog::SIGN_OUT_EVERYWHERE);
        self::assertSame([self::iriOf($user), strtolower((string) $admin->getId())], [$row['target_iri'], $row['actor_id']]);
    }

    /**
     * @return iterable<string, array{list<string>, list<string>, int}>
     */
    public static function refusals(): iterable
    {
        yield 'a plain user' => [['ROLE_USER'], ['ROLE_USER'], 403];
        yield 'a content admin' => [['ROLE_CMS_ADMIN'], ['ROLE_USER'], 403];
        yield 'a user admin on an admin who outranks them' => [['ROLE_USER_ADMIN'], ['ROLE_ADMIN'], 403];
    }

    /**
     * @param list<string> $callerRoles
     * @param list<string> $targetRoles
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('refusals')]
    public function test_signing_out_another_user_needs_a_user_admin_who_can_manage_them(array $callerRoles, array $targetRoles, int $status): void
    {
        $client = static::createClient();
        $user = self::createUser($targetRoles, 'target_user', 'target@example.com');
        self::createToken($user);
        self::loginWithRoles($client, $callerRoles, 'caller_user', 'caller@example.com');

        $client->request('POST', '/users/' . $user->getId() . '/sign_out_everywhere');

        self::assertResponseStatusCodeSame($status);
        self::assertRefreshTokenExpired($user, false);
        self::assertSame([], self::auditRows(AuditLog::SIGN_OUT_EVERYWHERE));
    }

    public function test_an_unknown_user_is_not_found(): void
    {
        $client = static::createClient();
        self::loginWithRoles($client, ['ROLE_USER_ADMIN']);

        $client->request('POST', '/users/00000000-0000-4000-8000-000000000000/sign_out_everywhere');

        self::assertResponseStatusCodeSame(404);
    }

    private static function reload(User $user): User
    {
        $manager = self::getEntityManager();
        $manager->clear();

        return $manager->find(User::class, $user->getId());
    }
}
