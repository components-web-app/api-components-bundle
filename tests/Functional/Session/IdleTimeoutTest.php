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
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Silverback\ApiComponentsBundle\Entity\Core\SiteConfigParameter;
use Silverback\ApiComponentsBundle\Exception\SessionEndedException;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLog;
use Silverback\ApiComponentsBundle\Helper\Session\IdleTimeout;
use Silverback\ApiComponentsBundle\Helper\Session\SignOutEverywhere;
use Silverback\ApiComponentsBundle\Security\EventListener\SessionLivenessListener;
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
    public function test_an_expired_jwt_is_refreshed_only_within_the_idle_limit_since_the_last_activity(array $roles, ?int $ownMinutes, int $idleMinutes, int $status): void
    {
        $client = static::createClient();
        $user = self::createUser($roles);
        null !== $ownMinutes && self::changeUser($user, static fn (User $stored) => $stored->setIdleTimeoutMinutes($ownMinutes));
        self::createRefreshToken($user, '+7 days', \sprintf('-%d minutes', $idleMinutes));
        self::setJwt($client, $user, -1);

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

    public function test_the_idle_window_does_not_grow_by_the_jwt_lifetime(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_CMS_ADMIN']);
        self::createRefreshToken($user, '+7 days', '-31 minutes');
        self::setJwt($client, $user, -1);

        $client->request('GET', '/me');

        self::assertResponseStatusCodeSame(401);
    }

    public function test_a_refresh_of_an_ended_session_is_recorded_as_revoked(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_USER']);
        self::createRefreshToken($user, '-1 second');
        self::setJwt($client, $user, -1);

        $client->request('GET', '/me');

        self::assertResponseStatusCodeSame(401);
        $row = self::assertOneAuditRow(AuditLog::SESSION_REFRESH);
        self::assertSame([AuditLog::FAILURE, IdleTimeout::REVOKED_REASON], [$row['outcome'], $row['reason']]);
    }

    public function test_an_ended_session_idle_for_longer_than_its_limit_is_recorded_as_revoked(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_CMS_ADMIN']);
        self::createRefreshToken($user, '-1 second', '-2 hours');
        self::setJwt($client, $user, -1);

        $client->request('GET', '/me');

        self::assertResponseStatusCodeSame(401);
        $row = self::assertOneAuditRow(AuditLog::SESSION_REFRESH);
        self::assertSame([AuditLog::FAILURE, IdleTimeout::REVOKED_REASON], [$row['outcome'], $row['reason']]);
    }

    /**
     * @return iterable<string, array{list<string>, int, int}>
     */
    public static function liveRequests(): iterable
    {
        yield 'a content admin back within 30 minutes' => [['ROLE_CMS_ADMIN'], 29, 200];
        yield 'a content admin back after 30 minutes' => [['ROLE_CMS_ADMIN'], 31, 401];
        yield 'a plain user back after a day' => [['ROLE_USER'], 1440, 200];
    }

    #[DataProvider('liveRequests')]
    public function test_a_jwt_that_has_not_expired_is_refused_once_its_session_is_idle(array $roles, int $idleMinutes, int $status): void
    {
        $client = static::createClient();
        $user = self::createUser($roles);
        self::createRefreshToken($user, '+7 days', \sprintf('-%d minutes', $idleMinutes));
        self::setJwt($client, $user, 10);

        $client->request('GET', '/me');

        self::assertResponseStatusCodeSame($status);
        self::assertRefreshTokenExpired($user, 401 === $status);
        if (401 === $status) {
            self::assertJwtCookieCleared();
            $row = self::assertOneAuditRow(AuditLog::SESSION_REFRESH);
            self::assertSame([AuditLog::FAILURE, IdleTimeout::REASON], [$row['outcome'], $row['reason']]);
        } else {
            self::assertSame([], self::auditRows(AuditLog::SESSION_REFRESH));
        }
    }

    /**
     * @return iterable<string, array{?string, bool}>
     */
    public static function activity(): iterable
    {
        yield 'never recorded' => [null, true];
        yield 'two minutes ago' => ['-2 minutes', true];
        yield 'a minute ago' => ['-60 seconds', true];
        yield 'thirty seconds ago' => ['-30 seconds', false];
    }

    #[DataProvider('activity')]
    public function test_a_request_records_activity_at_most_once_a_minute(?string $lastActivityAt, bool $recorded): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_CMS_ADMIN']);
        self::createRefreshToken($user, '+7 days', $lastActivityAt);
        $before = self::lastActivityOf($user);
        self::setJwt($client, $user, 10);

        $client->request('GET', '/me');

        self::assertResponseStatusCodeSame(200);
        $after = self::lastActivityOf($user);
        if ($recorded) {
            self::assertEqualsWithDelta(time(), $after, 5);
        } else {
            self::assertSame($before, $after);
        }
    }

    public function test_a_background_request_records_no_activity(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_CMS_ADMIN']);
        self::createRefreshToken($user, '+7 days', '-10 minutes');
        $before = self::lastActivityOf($user);
        self::setJwt($client, $user, 10);

        $client->request('GET', '/me', ['headers' => [SessionLivenessListener::BACKGROUND_HEADER => '1']]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame($before, self::lastActivityOf($user));
    }

    public function test_a_background_request_still_ends_an_idle_session(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_CMS_ADMIN']);
        self::createRefreshToken($user, '+7 days', '-31 minutes');
        self::setJwt($client, $user, 10);

        $client->request('GET', '/me', ['headers' => [SessionLivenessListener::BACKGROUND_HEADER => '1']]);

        self::assertResponseStatusCodeSame(401);
        self::assertRefreshTokenExpired($user);
    }

    public function test_a_request_whose_background_header_is_not_exactly_one_records_activity(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_CMS_ADMIN']);
        self::createRefreshToken($user, '+7 days', '-10 minutes');
        self::setJwt($client, $user, 10);

        $client->request('GET', '/me', ['headers' => [SessionLivenessListener::BACKGROUND_HEADER => 'true']]);

        self::assertEqualsWithDelta(time(), self::lastActivityOf($user), 5);
    }

    public function test_a_realtime_event_records_no_activity(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_CMS_ADMIN']);
        self::createRefreshToken($user, '+7 days', '-10 minutes');
        $before = self::lastActivityOf($user);
        self::setJwt($client, $user, 10);

        $client->request('POST', '/_/realtime', ['headers' => ['accept' => 'application/ld+json', 'content-type' => 'application/json'], 'json' => ['clientId' => '0b9f4f4e-3a8b-4bb7-9b0a-4a5d3c2e1f00', 'event' => 'presence', 'iri' => null, 'data' => ['state' => 'idle']]]);

        self::assertResponseStatusCodeSame(202);
        self::assertSame($before, self::lastActivityOf($user));
    }

    public function test_signing_in_records_activity(): void
    {
        $client = static::createClient();
        $user = self::loginWithRoles($client, ['ROLE_CMS_ADMIN']);

        self::assertEqualsWithDelta(time(), self::lastActivityOf($user, false), 5);
    }

    public function test_a_site_sets_its_own_default_and_who_it_applies_to(): void
    {
        static::bootKernel(['bundleConfig' => ['user' => ['idle_timeout' => ['default_minutes' => 5, 'roles' => ['ROLE_USER']]]]]);
        $client = static::createClient();
        $user = self::createUser(['ROLE_USER']);
        self::createRefreshToken($user, '+7 days', '-6 minutes');
        self::setJwt($client, $user, -1);

        $client->request('GET', '/me');

        self::assertResponseStatusCodeSame(401);
    }

    /**
     * @return iterable<string, array{list<string>, ?int, ?int, ?int}>
     */
    public static function limits(): iterable
    {
        yield 'a content admin' => [['ROLE_CMS_ADMIN'], null, 30, 30];
        yield 'a content admin with their own limit' => [['ROLE_CMS_ADMIN'], 10, 10, 30];
        yield 'a plain user' => [['ROLE_USER'], null, null, null];
        yield 'a plain user with their own limit' => [['ROLE_USER'], 20, 20, null];
    }

    #[DataProvider('limits')]
    public function test_me_shows_the_stored_the_effective_and_the_default_limit(array $roles, ?int $ownMinutes, ?int $effective, ?int $default): void
    {
        $client = static::createClient();
        $user = self::loginWithRoles($client, $roles);
        null !== $ownMinutes && self::changeUser($user, static fn (User $stored) => $stored->setIdleTimeoutMinutes($ownMinutes));

        $me = self::requestJsonLd($client, 'GET', '/me')->toArray();

        self::assertSame([$ownMinutes, $effective, $default], self::limitsOf($me));
    }

    public function test_a_user_admin_sees_another_users_limits(): void
    {
        $client = static::createClient();
        $editor = self::createUser(['ROLE_CMS_ADMIN'], 'editor_user', 'editor@example.com');
        self::loginWithRoles($client, ['ROLE_USER_ADMIN'], 'admin_user', 'admin@example.com');

        $user = self::requestJsonLd($client, 'GET', self::iriOf($editor))->toArray();

        self::assertSame([null, 30, 30], self::limitsOf($user));
    }

    public function test_a_promotion_that_changes_the_default_clears_the_users_own_limit(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_USER'], 'editor_user', 'editor@example.com');
        self::changeUser($user, static fn (User $stored) => $stored->setIdleTimeoutMinutes(1440));
        self::loginWithRoles($client, ['ROLE_SUPER_ADMIN'], 'admin_user', 'admin@example.com');

        $patched = self::requestJsonLd($client, 'PATCH', self::iriOf($user), ['roles' => ['ROLE_CMS_ADMIN']])->toArray();

        self::assertResponseStatusCodeSame(200);
        self::assertSame([null, 30, 30], self::limitsOf($patched));
    }

    public function test_a_promotion_that_also_sets_the_limit_keeps_it(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_USER'], 'editor_user', 'editor@example.com');
        self::changeUser($user, static fn (User $stored) => $stored->setIdleTimeoutMinutes(1440));
        self::loginWithRoles($client, ['ROLE_SUPER_ADMIN'], 'admin_user', 'admin@example.com');

        $patched = self::requestJsonLd($client, 'PATCH', self::iriOf($user), ['roles' => ['ROLE_CMS_ADMIN'], 'idleTimeoutMinutes' => 60])->toArray();

        self::assertResponseStatusCodeSame(200);
        self::assertSame([60, 60, 30], self::limitsOf($patched));
    }

    public function test_a_role_change_that_keeps_the_default_keeps_the_users_own_limit(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_CMS_ADMIN'], 'editor_user', 'editor@example.com');
        self::changeUser($user, static fn (User $stored) => $stored->setIdleTimeoutMinutes(10));
        self::loginWithRoles($client, ['ROLE_SUPER_ADMIN'], 'admin_user', 'admin@example.com');

        $patched = self::requestJsonLd($client, 'PATCH', self::iriOf($user), ['roles' => ['ROLE_ADMIN']])->toArray();

        self::assertResponseStatusCodeSame(200);
        self::assertSame([10, 10, 30], self::limitsOf($patched));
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
        yield 'a user admin choosing 30 for themselves' => [['ROLE_USER_ADMIN'], 30, 200];
        yield 'a user admin choosing a day for themselves' => [['ROLE_USER_ADMIN'], 1440, 422];
        yield 'a super admin choosing a day for themselves' => [['ROLE_SUPER_ADMIN'], 1440, 422];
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

        $patched = self::requestJsonLd($client, 'PATCH', self::iriOf($user), ['idleTimeoutMinutes' => 480])->toArray();

        self::assertResponseStatusCodeSame(200);
        self::assertSame([480, 480, 30], self::limitsOf($patched));
    }

    /**
     * @return iterable<string, array{string, int, string, string}>
     */
    public static function endedSessions(): iterable
    {
        yield 'an idle session on a request' => ['-31 minutes', 10, '+7 days', IdleTimeout::REASON];
        yield 'an idle session on a refresh' => ['-31 minutes', -1, '+7 days', IdleTimeout::REASON];
        yield 'an ended session on a request' => ['-1 minute', 10, '-1 second', IdleTimeout::REVOKED_REASON];
        yield 'an ended session on a refresh' => ['-1 minute', -1, '-1 second', IdleTimeout::REVOKED_REASON];
    }

    #[DataProvider('endedSessions')]
    public function test_a_session_that_ended_is_a_private_problem_naming_why_and_clears_the_cookies(string $lastActivityAt, int $jwtExpiresInMinutes, string $sessionExpiresAt, string $reason): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_CMS_ADMIN']);
        self::createRefreshToken($user, $sessionExpiresAt, $lastActivityAt);
        self::setJwt($client, $user, $jwtExpiresInMinutes);

        $response = $client->request('GET', '/_/routes');

        self::assertResponseStatusCodeSame(401);
        self::assertSame(['application/problem+json', 'no-store, private'], [$response->getHeaders(false)['content-type'][0], $response->getHeaders(false)['cache-control'][0]]);
        self::assertSame(['title' => 'An error occurred', 'status' => 401, 'detail' => SessionEndedException::DETAILS[$reason], 'reason' => $reason], $response->toArray(false));
        self::assertJwtCookieCleared();
        self::assertMercureCookieCleared();
    }

    public function test_a_session_signed_out_everywhere_is_revoked(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_CMS_ADMIN']);
        self::createRefreshToken($user, '+7 days', '-1 minute');
        self::setJwt($client, $user, 10);
        $stored = static::getEntityManager()->find(User::class, $user->getId());
        self::assertInstanceOf(User::class, $stored);
        static::getContainer()->get(SignOutEverywhere::class)->signOut($stored);

        $response = $client->request('GET', '/me');

        self::assertResponseStatusCodeSame(401);
        self::assertSame(IdleTimeout::REVOKED_REASON, $response->toArray(false)['reason']);
    }

    public function test_a_jwt_that_is_merely_invalid_names_no_reason(): void
    {
        $client = static::createClient();
        $client->getKernelBrowser()->getCookieJar()->set(new Cookie('api_components', 'x.y.z'));

        $response = $client->request('GET', '/me');

        self::assertResponseStatusCodeSame(401);
        self::assertArrayNotHasKey('reason', $response->toArray(false));
    }

    /**
     * @return iterable<string, array{string, list<string>, int, int}>
     */
    public static function siteDefaults(): iterable
    {
        yield 'a content admin back within the site setting of 60' => ['60', ['ROLE_CMS_ADMIN'], 59, 200];
        yield 'a content admin back after the site setting of 60' => ['60', ['ROLE_CMS_ADMIN'], 61, 401];
        yield 'a content admin back after the site setting of 10' => ['10', ['ROLE_CMS_ADMIN'], 11, 401];
        yield 'a content admin back after a day with the site setting off' => ['off', ['ROLE_CMS_ADMIN'], 1440, 200];
        yield 'a plain user back after the site setting of 10' => ['10', ['ROLE_USER'], 11, 200];
    }

    #[DataProvider('siteDefaults')]
    public function test_the_site_setting_replaces_the_configured_default_for_admins(string $setting, array $roles, int $idleMinutes, int $status): void
    {
        $client = static::createClient();
        self::setSiteIdleTimeout($setting);
        $user = self::createUser($roles);
        self::createRefreshToken($user, '+7 days', \sprintf('-%d minutes', $idleMinutes));
        self::setJwt($client, $user, 10);

        $client->request('GET', '/me');

        self::assertResponseStatusCodeSame($status);
    }

    /**
     * @return iterable<string, array{string, list<string>, ?int}>
     */
    public static function siteDefaultsShown(): iterable
    {
        yield 'a content admin with the site setting at 60' => ['60', ['ROLE_CMS_ADMIN'], 60];
        yield 'a content admin with the site setting off' => ['off', ['ROLE_CMS_ADMIN'], null];
        yield 'a plain user with the site setting at 60' => ['60', ['ROLE_USER'], null];
    }

    #[DataProvider('siteDefaultsShown')]
    public function test_me_shows_the_site_setting_as_the_default(string $setting, array $roles, ?int $default): void
    {
        $client = static::createClient();
        self::setSiteIdleTimeout($setting);
        self::loginWithRoles($client, $roles);

        $me = self::requestJsonLd($client, 'GET', '/me')->toArray();

        self::assertSame([null, $default, $default], self::limitsOf($me));
    }

    /**
     * @return iterable<string, array{string, int, int}>
     */
    public static function ownSettingsUnderTheSiteSetting(): iterable
    {
        yield 'up to the site setting of 60' => ['60', 60, 200];
        yield 'beyond the site setting of 60' => ['60', 61, 422];
        yield 'beyond the site setting of 10' => ['10', 20, 422];
        yield 'a day with the site setting off' => ['off', 1440, 200];
    }

    #[DataProvider('ownSettingsUnderTheSiteSetting')]
    public function test_an_admin_may_choose_only_up_to_the_site_setting(string $setting, int $minutes, int $status): void
    {
        $client = static::createClient();
        self::setSiteIdleTimeout($setting);
        $user = self::loginWithRoles($client, ['ROLE_CMS_ADMIN']);

        self::requestJsonLd($client, 'PATCH', self::iriOf($user), ['idleTimeoutMinutes' => $minutes]);

        self::assertResponseStatusCodeSame($status);
    }

    public function test_a_super_admin_gives_another_admin_more_than_the_site_setting(): void
    {
        $client = static::createClient();
        self::setSiteIdleTimeout('10');
        $user = self::createUser(['ROLE_CMS_ADMIN'], 'editor_user', 'editor@example.com');
        self::loginWithRoles($client, ['ROLE_SUPER_ADMIN'], 'admin_user', 'admin@example.com');

        $patched = self::requestJsonLd($client, 'PATCH', self::iriOf($user), ['idleTimeoutMinutes' => 1440])->toArray();

        self::assertResponseStatusCodeSame(200);
        self::assertSame([1440, 1440, 10], self::limitsOf($patched));
    }

    /**
     * @return iterable<string, array{string, list<string>, int, int}>
     */
    public static function siteRoles(): iterable
    {
        yield 'a plain user back within 30 minutes when the site names everyone signed in' => ['ROLE_USER', ['ROLE_USER'], 29, 200];
        yield 'a plain user back after 30 minutes when the site names everyone signed in' => ['ROLE_USER', ['ROLE_USER'], 31, 401];
        yield 'a content admin back after a day when the site names super admins only' => ['ROLE_SUPER_ADMIN', ['ROLE_CMS_ADMIN'], 1440, 200];
        yield 'a super admin back after 30 minutes when the site names super admins only' => ['ROLE_SUPER_ADMIN', ['ROLE_SUPER_ADMIN'], 31, 401];
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('siteRoles')]
    public function test_the_site_roles_setting_decides_whose_idle_sessions_end(string $siteRoles, array $roles, int $idleMinutes, int $status): void
    {
        $client = static::createClient();
        self::setSiteIdleTimeoutRoles($siteRoles);
        $user = self::createUser($roles);
        self::createRefreshToken($user, '+7 days', \sprintf('-%d minutes', $idleMinutes));
        self::setJwt($client, $user, 10);

        $client->request('GET', '/me');

        self::assertResponseStatusCodeSame($status);
    }

    /**
     * @return iterable<string, array{?string, ?string, list<string>, ?int}>
     */
    public static function siteRolesShown(): iterable
    {
        yield 'a plain user when the site names everyone signed in' => ['ROLE_USER', null, ['ROLE_USER'], 30];
        yield 'a plain user with the site setting at 60 when the site names everyone signed in' => ['ROLE_USER', '60', ['ROLE_USER'], 60];
        yield 'a content admin when the site names super admins only' => ['ROLE_SUPER_ADMIN', '60', ['ROLE_CMS_ADMIN'], null];
        yield 'a super admin when the site names super admins only' => ['ROLE_SUPER_ADMIN', '60', ['ROLE_SUPER_ADMIN'], 60];
        yield 'a content admin when the site roles are unset' => [null, null, ['ROLE_CMS_ADMIN'], 30];
        yield 'a plain user when the site roles are unset' => [null, null, ['ROLE_USER'], null];
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('siteRolesShown')]
    public function test_me_shows_the_default_of_the_site_roles_setting(?string $siteRoles, ?string $siteMinutes, array $roles, ?int $default): void
    {
        $client = static::createClient();
        self::setSiteIdleTimeoutRoles($siteRoles);
        null !== $siteMinutes && self::setSiteIdleTimeout($siteMinutes);
        self::loginWithRoles($client, $roles);

        $me = self::requestJsonLd($client, 'GET', '/me')->toArray();

        self::assertSame([null, $default, $default], self::limitsOf($me));
    }

    /**
     * @return iterable<string, array{string, list<string>, int, int}>
     */
    public static function ownSettingsUnderTheSiteRoles(): iterable
    {
        yield 'a plain user choosing a day when the site names everyone signed in' => ['ROLE_USER', ['ROLE_USER'], 1440, 422];
        yield 'a plain user choosing 30 when the site names everyone signed in' => ['ROLE_USER', ['ROLE_USER'], 30, 200];
        yield 'a content admin choosing a day when the site names super admins only' => ['ROLE_SUPER_ADMIN', ['ROLE_CMS_ADMIN'], 1440, 200];
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('ownSettingsUnderTheSiteRoles')]
    public function test_a_user_may_choose_only_up_to_the_default_of_the_site_roles_setting(string $siteRoles, array $roles, int $minutes, int $status): void
    {
        $client = static::createClient();
        self::setSiteIdleTimeoutRoles($siteRoles);
        $user = self::loginWithRoles($client, $roles);

        self::requestJsonLd($client, 'PATCH', self::iriOf($user), ['idleTimeoutMinutes' => $minutes]);

        self::assertResponseStatusCodeSame($status);
    }

    /**
     * @return iterable<string, array{string, list<?int>}>
     */
    public static function promotionsUnderTheSiteRoles(): iterable
    {
        yield 'to a content admin when the site names super admins only, so neither has a default' => ['ROLE_SUPER_ADMIN', [1440, 1440, null]];
        yield 'to a content admin when the site names everyone signed in, so both have the same default' => ['ROLE_USER', [1440, 1440, 30]];
    }

    /**
     * @param list<?int> $limits
     */
    #[DataProvider('promotionsUnderTheSiteRoles')]
    public function test_a_promotion_that_keeps_the_default_of_the_site_roles_setting_keeps_the_users_own_limit(string $siteRoles, array $limits): void
    {
        $client = static::createClient();
        self::setSiteIdleTimeoutRoles($siteRoles);
        $user = self::createUser(['ROLE_USER'], 'editor_user', 'editor@example.com');
        self::changeUser($user, static fn (User $stored) => $stored->setIdleTimeoutMinutes(1440));
        self::loginWithRoles($client, ['ROLE_SUPER_ADMIN'], 'admin_user', 'admin@example.com');

        $patched = self::requestJsonLd($client, 'PATCH', self::iriOf($user), ['roles' => ['ROLE_CMS_ADMIN']])->toArray();

        self::assertResponseStatusCodeSame(200);
        self::assertSame($limits, self::limitsOf($patched));
    }

    public function test_a_promotion_into_the_site_roles_setting_clears_the_users_own_limit(): void
    {
        $client = static::createClient();
        self::setSiteIdleTimeoutRoles('ROLE_SUPER_ADMIN');
        $user = self::createUser(['ROLE_CMS_ADMIN'], 'editor_user', 'editor@example.com');
        self::changeUser($user, static fn (User $stored) => $stored->setIdleTimeoutMinutes(1440));
        self::loginWithRoles($client, ['ROLE_SUPER_ADMIN'], 'admin_user', 'admin@example.com');

        $patched = self::requestJsonLd($client, 'PATCH', self::iriOf($user), ['roles' => ['ROLE_SUPER_ADMIN']])->toArray();

        self::assertResponseStatusCodeSame(200);
        self::assertSame([null, 30, 30], self::limitsOf($patched));
    }

    private static function setSiteIdleTimeout(string $value): void
    {
        static::persistAndFlush((new SiteConfigParameter())->setKey(IdleTimeout::SITE_CONFIG_KEY)->setValue($value));
    }

    private static function setSiteIdleTimeoutRoles(?string $value): void
    {
        static::persistAndFlush((new SiteConfigParameter())->setKey(IdleTimeout::SITE_CONFIG_ROLES_KEY)->setValue($value));
    }

    /**
     * @param array<string, mixed> $user
     *
     * @return list<mixed>
     */
    private static function limitsOf(array $user): array
    {
        return array_map(static fn (string $key): mixed => \array_key_exists($key, $user) ? $user[$key] : 'missing', ['idleTimeoutMinutes', 'effectiveIdleTimeoutMinutes', 'defaultIdleTimeoutMinutes']);
    }

    private static function lastActivityOf(User $user, bool $bySession = true): ?int
    {
        $connection = static::getEntityManager()->getConnection();
        $value = $bySession
            ? $connection->fetchOne('SELECT last_activity_at FROM _acb_refresh_token WHERE session_id = ?', [static::sessionIdOf($user)])
            : $connection->fetchOne('SELECT last_activity_at FROM _acb_refresh_token WHERE user_id = ?', [(string) $user->getId()]);

        return \is_string($value) ? (new \DateTimeImmutable($value, new \DateTimeZone('UTC')))->getTimestamp() : null;
    }

    private static function setJwt(Client $client, User $user, int $expiresInMinutes): void
    {
        $encoder = static::getContainer()->get(JWTEncoderInterface::class);
        $payload = $encoder->decode(static::getContainer()->get(JWTTokenManagerInterface::class)->createFromPayload($user, ['sid' => static::sessionIdOf($user)]));
        $token = $encoder->encode(['exp' => time() + $expiresInMinutes * 60] + $payload);
        static::rebootKernel();
        $client->getKernelBrowser()->getCookieJar()->set(new Cookie('api_components', $token));
        $client->getKernelBrowser()->setServerParameter('HTTP_AUTHORIZATION', '');
    }
}
