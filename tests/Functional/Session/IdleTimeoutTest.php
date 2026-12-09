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
use PHPUnit\Framework\Attributes\DataProvider;
use Silverback\ApiComponentsBundle\AuditLog\AuditLog;
use Silverback\ApiComponentsBundle\Security\Session\IdleTimeout;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuditLogTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\User\UserTrait;
use Symfony\Component\BrowserKit\Cookie;

final class IdleTimeoutTest extends FunctionalTestCase
{
    use AuditLogTrait;
    use UserTrait;

    /**
     * @return iterable<string, array{list<string>, ?int, int, int}>
     */
    public static function refreshes(): iterable
    {
        yield 'a content admin back within 30 minutes' => [['ROLE_CMS_ADMIN'], null, 29, 200];
        yield 'a content admin back after 30 minutes' => [['ROLE_CMS_ADMIN'], null, 31, 401];
        yield 'a user admin back after 30 minutes' => [['ROLE_USER_ADMIN'], null, 31, 401];
        yield 'a super admin back after 30 minutes' => [['ROLE_SUPER_ADMIN'], null, 31, 401];
        yield 'a plain user back after a day' => [['ROLE_USER'], null, 1440, 200];
        yield 'a plain user with their own 10 minutes back after 11' => [['ROLE_USER'], 10, 11, 401];
        yield 'a content admin with their own 10 minutes back after 11' => [['ROLE_CMS_ADMIN'], 10, 11, 401];
        yield 'a content admin given 120 minutes back after 60' => [['ROLE_CMS_ADMIN'], 120, 60, 200];
    }

    #[DataProvider('refreshes')]
    public function test_an_expired_jwt_is_refreshed_only_within_the_idle_limit(array $roles, ?int $ownMinutes, int $idleMinutes, int $status): void
    {
        $client = static::createClient();
        $user = self::createUser($roles);
        null !== $ownMinutes && self::changeUser($user, static fn (User $stored) => $stored->setIdleTimeoutMinutes($ownMinutes));
        self::createRefreshToken($user, '+7 days');
        self::setJwtExpiredMinutesAgo($client, $user, $idleMinutes);

        $client->request('GET', '/me');

        self::assertResponseStatusCodeSame($status);
        self::assertRefreshTokenExpired($user, 401 === $status);
        if (401 === $status) {
            self::assertJwtCookieCleared();
            $row = self::assertOneAuditRow(AuditLog::SESSION_REFRESH);
            self::assertSame([AuditLog::FAILURE, IdleTimeout::REASON, self::iriOf($user)], [$row['outcome'], $row['reason'], $row['target_iri']]);
        } else {
            self::assertSame([], self::auditRows(AuditLog::SESSION_REFRESH));
        }
    }

    public function test_a_refresh_of_an_ended_session_is_recorded_as_revoked(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_USER']);
        self::createRefreshToken($user, '-1 second');
        self::setJwtExpiredMinutesAgo($client, $user, 1);

        $client->request('GET', '/me');

        self::assertResponseStatusCodeSame(401);
        $row = self::assertOneAuditRow(AuditLog::SESSION_REFRESH);
        self::assertSame([AuditLog::FAILURE, 'session_revoked'], [$row['outcome'], $row['reason']]);
    }

    public function test_a_site_sets_its_own_default_and_who_it_applies_to(): void
    {
        static::bootKernel(['bundleConfig' => ['user' => ['idle_timeout' => ['default_minutes' => 5, 'roles' => ['ROLE_USER']]]]]);
        $client = static::createClient();
        $user = self::createUser(['ROLE_USER']);
        self::createRefreshToken($user, '+7 days');
        self::setJwtExpiredMinutesAgo($client, $user, 6);

        $client->request('GET', '/me');

        self::assertResponseStatusCodeSame(401);
    }

    /**
     * @return iterable<string, array{list<string>, ?int, ?int}>
     */
    public static function effectiveLimits(): iterable
    {
        yield 'a content admin' => [['ROLE_CMS_ADMIN'], null, 30];
        yield 'a plain user' => [['ROLE_USER'], null, null];
        yield 'a plain user with their own limit' => [['ROLE_USER'], 20, 20];
    }

    #[DataProvider('effectiveLimits')]
    public function test_me_shows_the_stored_and_the_effective_limit(array $roles, ?int $ownMinutes, ?int $effective): void
    {
        $client = static::createClient();
        $user = self::loginWithRoles($client, $roles);
        null !== $ownMinutes && self::changeUser($user, static fn (User $stored) => $stored->setIdleTimeoutMinutes($ownMinutes));

        $me = self::requestJsonLd($client, 'GET', '/me')->toArray();

        self::assertSame([$ownMinutes, $effective], [$me['idleTimeoutMinutes'] ?? null, $me['effectiveIdleTimeoutMinutes'] ?? null]);
    }

    /**
     * @return iterable<string, array{list<string>, int, int}>
     */
    public static function ownSettings(): iterable
    {
        yield 'a content admin choosing 10' => [['ROLE_CMS_ADMIN'], 10, 200];
        yield 'a content admin choosing 30' => [['ROLE_CMS_ADMIN'], 30, 200];
        yield 'a content admin choosing 31' => [['ROLE_CMS_ADMIN'], 31, 422];
        yield 'a plain user choosing a day' => [['ROLE_USER'], 1440, 200];
        yield 'a user admin choosing a day' => [['ROLE_USER_ADMIN'], 1440, 200];
        yield 'four minutes' => [['ROLE_USER'], 4, 422];
        yield 'more than a day' => [['ROLE_USER'], 1441, 422];
    }

    #[DataProvider('ownSettings')]
    public function test_a_user_may_choose_only_a_shorter_limit_than_their_default(array $roles, int $minutes, int $status): void
    {
        $client = static::createClient();
        $user = self::loginWithRoles($client, $roles);

        self::requestJsonLd($client, 'PATCH', self::iriOf($user), ['idleTimeoutMinutes' => $minutes]);

        self::assertResponseStatusCodeSame($status);
        if (422 === $status) {
            self::assertSame('idleTimeoutMinutes', $client->getResponse()->toArray(false)['violations'][0]['propertyPath']);
        }
    }

    public function test_a_super_admin_gives_a_content_admin_a_longer_limit(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_CMS_ADMIN'], 'editor_user', 'editor@example.com');
        self::loginWithRoles($client, ['ROLE_SUPER_ADMIN'], 'admin_user', 'admin@example.com');

        self::requestJsonLd($client, 'PATCH', self::iriOf($user), ['idleTimeoutMinutes' => 480]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame([480, 480], [$client->getResponse()->toArray()['idleTimeoutMinutes'], $client->getResponse()->toArray()['effectiveIdleTimeoutMinutes']]);
    }

    private static function setJwtExpiredMinutesAgo(Client $client, User $user, int $minutes): void
    {
        $token = static::getContainer()->get(JWTEncoderInterface::class)->encode([
            'exp' => time() - $minutes * 60,
            'username' => $user->getUsername(),
            'sid' => static::sessionIdOf($user),
        ]);
        static::rebootKernel();
        $client->getKernelBrowser()->getCookieJar()->set(new Cookie('api_components', $token));
        $client->getKernelBrowser()->setServerParameter('HTTP_AUTHORIZATION', '');
    }
}
