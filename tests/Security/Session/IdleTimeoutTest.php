<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Security\Session;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\RefreshToken\Storage\LiveSession;
use Silverback\ApiComponentsBundle\Security\AdminRoles;
use Silverback\ApiComponentsBundle\Security\Session\IdleTimeout;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Symfony\Component\Security\Core\Role\RoleHierarchy;
use Symfony\Component\Security\Core\User\InMemoryUser;

final class IdleTimeoutTest extends TestCase
{
    /**
     * @return iterable<string, array{list<string>, ?int, int|string|null, ?int}>
     */
    public static function limits(): iterable
    {
        yield 'a content admin gets the default' => [['ROLE_CMS_ADMIN'], null, 30, 30];
        yield 'a super admin reaches a default role' => [['ROLE_SUPER_ADMIN'], null, 30, 30];
        yield 'a plain user has no limit' => [['ROLE_USER'], null, 30, null];
        yield 'their own limit wins over the default' => [['ROLE_CMS_ADMIN'], 120, 30, 120];
        yield 'their own limit applies without a default role' => [['ROLE_USER'], 10, 30, 10];
        yield 'no default' => [['ROLE_CMS_ADMIN'], null, null, null];
        yield 'an empty default is none' => [['ROLE_CMS_ADMIN'], null, '', null];
        yield 'a default from the environment' => [['ROLE_CMS_ADMIN'], null, '15', 15];
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('limits')]
    public function test_the_limit_is_the_users_own_else_the_default_for_their_roles(array $roles, ?int $own, int|string|null $default, ?int $expected): void
    {
        $user = (new User())->setRoles($roles)->setIdleTimeoutMinutes($own);

        self::assertSame($expected, self::idleTimeout($default)->minutesFor($user));
    }

    public function test_idle_means_strictly_longer_than_the_limit_since_the_last_activity(): void
    {
        $user = (new User())->setRoles(['ROLE_CMS_ADMIN']);
        $idleTimeout = self::idleTimeout(30);
        $session = new LiveSession(new \DateTimeImmutable('@1000'));

        self::assertSame([false, false, true], [
            $idleTimeout->isIdle($user, $session, new \DateTimeImmutable('@' . (1000 + 1799))),
            $idleTimeout->isIdle($user, $session, new \DateTimeImmutable('@' . (1000 + 1800))),
            $idleTimeout->isIdle($user, $session, new \DateTimeImmutable('@' . (1000 + 1801))),
        ]);
    }

    public function test_a_user_with_no_limit_is_never_idle(): void
    {
        self::assertFalse(self::idleTimeout(30)->isIdle((new User())->setRoles(['ROLE_USER']), new LiveSession(new \DateTimeImmutable('@0')), new \DateTimeImmutable('@1000000')));
    }

    public function test_a_session_with_no_recorded_activity_is_never_idle(): void
    {
        self::assertFalse(self::idleTimeout(30)->isIdle((new User())->setRoles(['ROLE_CMS_ADMIN']), new LiveSession(null, ['ROLE_CMS_ADMIN']), new \DateTimeImmutable('@1000000')));
    }

    public function test_the_stored_roles_and_limit_of_the_session_win_over_the_signed_in_user(): void
    {
        $idleTimeout = self::idleTimeout(30);
        $user = (new User())->setRoles(['ROLE_USER'])->setIdleTimeoutMinutes(1440);
        $now = new \DateTimeImmutable('@' . (1000 + 31 * 60));

        self::assertSame([true, false, true], [
            $idleTimeout->isIdle($user, new LiveSession(new \DateTimeImmutable('@1000'), ['ROLE_CMS_ADMIN'], null), $now),
            $idleTimeout->isIdle($user, new LiveSession(new \DateTimeImmutable('@1000'), ['ROLE_CMS_ADMIN'], 60), $now),
            $idleTimeout->isIdle($user, new LiveSession(new \DateTimeImmutable('@1000'), ['ROLE_USER'], 10), $now),
        ]);
    }

    public function test_a_user_the_storage_says_nothing_about_is_judged_by_its_own_state(): void
    {
        $idleTimeout = self::idleTimeout(30);
        $session = new LiveSession(new \DateTimeImmutable('@1000'));
        $now = new \DateTimeImmutable('@' . (1000 + 31 * 60));

        self::assertSame([true, false, false], [
            $idleTimeout->isIdle((new User())->setRoles(['ROLE_CMS_ADMIN']), $session, $now),
            $idleTimeout->isIdle((new User())->setRoles(['ROLE_CMS_ADMIN'])->setIdleTimeoutMinutes(60), $session, $now),
            $idleTimeout->isIdle(new InMemoryUser('admin', null, ['ROLE_CMS_ADMIN']), $session, $now),
        ]);
    }

    public function test_the_default_and_the_limit_for_roles(): void
    {
        $idleTimeout = self::idleTimeout(30);

        self::assertSame([30, null, 30, 10, null], [
            $idleTimeout->defaultForRoles(['ROLE_SUPER_ADMIN']),
            $idleTimeout->defaultForRoles(['ROLE_USER']),
            $idleTimeout->limit(null, [1 => 'ROLE_USER_ADMIN']),
            $idleTimeout->limit(10, ['ROLE_CMS_ADMIN']),
            $idleTimeout->limit(null, []),
        ]);
    }

    /**
     * @return iterable<string, array{int|string}>
     */
    public static function invalidDefaults(): iterable
    {
        yield 'zero from the environment' => ['0'];
        yield 'not a number' => ['abc'];
        yield 'four' => [4];
        yield 'more than a day' => [1441];
        yield 'a fraction' => ['7.5'];
        yield 'a negative number' => ['-10'];
        yield 'a number followed by text' => ['30 minutes'];
    }

    #[DataProvider('invalidDefaults')]
    public function test_a_default_outside_five_minutes_to_a_day_is_refused(int|string $default): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('silverback_api_components.user.idle_timeout.default_minutes must be a whole number of minutes from 5 to 1440, or empty for none, got "%s".', $default));

        self::idleTimeout($default);
    }

    public function test_the_bounds_are_accepted(): void
    {
        self::assertSame([5, 1440, 1440], [
            self::idleTimeout(5)->defaultForRoles(['ROLE_CMS_ADMIN']),
            self::idleTimeout(1440)->defaultForRoles(['ROLE_CMS_ADMIN']),
            self::idleTimeout('1440')->defaultForRoles(['ROLE_CMS_ADMIN']),
        ]);
    }

    public function test_the_default_applies_only_to_the_configured_roles(): void
    {
        $idleTimeout = new IdleTimeout(new RoleHierarchy(AdminRoles::HIERARCHY), 5, ['ROLE_USER']);

        self::assertSame(5, $idleTimeout->defaultFor((new User())->setRoles(['ROLE_USER'])));
    }

    private static function idleTimeout(int|string|null $default): IdleTimeout
    {
        return new IdleTimeout(new RoleHierarchy(AdminRoles::HIERARCHY), $default);
    }
}
