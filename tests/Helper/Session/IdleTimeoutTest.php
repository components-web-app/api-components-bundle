<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Helper\Session;

use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Entity\Core\SiteConfigParameter;
use Silverback\ApiComponentsBundle\Helper\Session\IdleTimeout;
use Silverback\ApiComponentsBundle\Helper\Session\IdleTimeoutSiteSetting;
use Silverback\ApiComponentsBundle\RefreshToken\Storage\LiveSession;
use Silverback\ApiComponentsBundle\Repository\Core\SiteConfigParameterRepository;
use Silverback\ApiComponentsBundle\Security\AdminRoles;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Symfony\Component\Security\Core\Role\RoleHierarchy;
use Symfony\Component\Security\Core\User\InMemoryUser;

final class IdleTimeoutTest extends TestCase
{
    use SessionDatabaseTrait;

    /**
     * @return iterable<string, array{list<string>, ?int, int|string|null, ?int}>
     */
    public static function limits(): iterable
    {
        yield 'a content admin gets the default' => [['ROLE_CMS_ADMIN'], null, 30, 30];
        yield 'a super admin reaches a default role' => [['ROLE_SUPER_ADMIN'], null, 30, 30];
        yield 'a content editor gets the default' => [['ROLE_CMS_EDITOR'], null, 30, 30];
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

    /**
     * @return iterable<string, array{?string, int|string|null, list<string>, ?int, ?int}>
     */
    public static function siteSettings(): iterable
    {
        yield 'a content admin with the site at 60' => ['60', 30, ['ROLE_CMS_ADMIN'], null, 60];
        yield 'a content admin with the site off' => ['off', 30, ['ROLE_CMS_ADMIN'], null, null];
        yield 'a content admin with the site unset' => [null, 30, ['ROLE_CMS_ADMIN'], null, 30];
        yield 'a content admin with an invalid site value' => ['abc', 30, ['ROLE_CMS_ADMIN'], null, 30];
        yield 'a content admin with the site at 60 and no configured default' => ['60', null, ['ROLE_CMS_ADMIN'], null, 60];
        yield 'a content admin with their own limit and the site at 60' => ['60', 30, ['ROLE_CMS_ADMIN'], 10, 10];
        yield 'a plain user with the site at 60' => ['60', 30, ['ROLE_USER'], null, null];
        yield 'a content editor with the site at 60' => ['60', 30, ['ROLE_CMS_EDITOR'], null, 60];
    }

    #[DataProvider('siteSettings')]
    public function test_the_site_setting_replaces_the_configured_default_for_the_configured_roles(?string $site, int|string|null $configured, array $roles, ?int $own, ?int $expected): void
    {
        $this->setUpSessionDatabase();
        if (null !== $site) {
            $this->entityManager->persist((new SiteConfigParameter())->setKey(IdleTimeout::SITE_CONFIG_KEY)->setValue($site));
            $this->entityManager->flush();
        }
        $idleTimeout = new IdleTimeout(new RoleHierarchy(AdminRoles::HIERARCHY), $configured, IdleTimeout::DEFAULT_ROLES, new IdleTimeoutSiteSetting(new SiteConfigParameterRepository($this->registry)));

        self::assertSame($expected, $idleTimeout->limit($own, $roles));
    }

    /**
     * @return iterable<string, array{?string, ?string, list<string>, ?int}>
     */
    public static function siteRoles(): iterable
    {
        yield 'a plain user when the site names everyone signed in' => ['ROLE_USER', null, ['ROLE_USER'], 30];
        yield 'a plain user gets the site minutes when the site names everyone signed in' => ['ROLE_USER', '60', ['ROLE_USER'], 60];
        yield 'a plain user when the site names admins only' => ['ROLE_ADMIN', '60', ['ROLE_USER'], null];
        yield 'a content admin when the site names super admins only' => ['ROLE_SUPER_ADMIN', '60', ['ROLE_CMS_ADMIN'], null];
        yield 'a super admin when the site names super admins only' => ['ROLE_SUPER_ADMIN', '60', ['ROLE_SUPER_ADMIN'], 60];
        yield 'a content editor reached through the hierarchy' => ['ROLE_CMS_EDITOR', null, ['ROLE_ADMIN'], 30];
        yield 'a content admin when the site roles are unset' => [null, '60', ['ROLE_CMS_ADMIN'], 60];
        yield 'a plain user when the site roles are unset' => [null, '60', ['ROLE_USER'], null];
        yield 'a plain user when the site roles are invalid' => ['ROLE_OTHER', '60', ['ROLE_USER'], null];
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('siteRoles')]
    public function test_the_site_roles_setting_replaces_the_configured_roles(?string $siteRoles, ?string $siteMinutes, array $roles, ?int $expected): void
    {
        $this->setUpSessionDatabase();
        null !== $siteRoles && $this->entityManager->persist((new SiteConfigParameter())->setKey(IdleTimeout::SITE_CONFIG_ROLES_KEY)->setValue($siteRoles));
        null !== $siteMinutes && $this->entityManager->persist((new SiteConfigParameter())->setKey(IdleTimeout::SITE_CONFIG_KEY)->setValue($siteMinutes));
        $this->entityManager->flush();
        $idleTimeout = new IdleTimeout(new RoleHierarchy(AdminRoles::HIERARCHY), 30, IdleTimeout::DEFAULT_ROLES, new IdleTimeoutSiteSetting(new SiteConfigParameterRepository($this->registry)));

        self::assertSame([$expected, $expected], [$idleTimeout->defaultForRoles($roles), $idleTimeout->defaultFor((new User())->setRoles($roles))]);
    }

    public function test_a_configured_role_the_site_could_not_name_still_reads_the_site_setting(): void
    {
        $this->setUpSessionDatabase();
        $this->entityManager->persist((new SiteConfigParameter())->setKey(IdleTimeout::SITE_CONFIG_KEY)->setValue('60'));
        $this->entityManager->flush();
        $idleTimeout = new IdleTimeout(new RoleHierarchy(AdminRoles::HIERARCHY), 30, ['ROLE_DESK', 'ROLE_KIOSK'], new IdleTimeoutSiteSetting(new SiteConfigParameterRepository($this->registry)));

        self::assertSame(60, $idleTimeout->defaultForRoles(['ROLE_KIOSK']));
    }

    public function test_a_role_the_site_names_counts_even_when_it_reaches_no_other(): void
    {
        $this->setUpSessionDatabase();
        $this->entityManager->persist((new SiteConfigParameter())->setKey(IdleTimeout::SITE_CONFIG_ROLES_KEY)->setValue('ROLE_SUPER_ADMIN'));
        $this->entityManager->flush();
        $idleTimeout = new IdleTimeout(new RoleHierarchy([]), 30, IdleTimeout::DEFAULT_ROLES, new IdleTimeoutSiteSetting(new SiteConfigParameterRepository($this->registry)));

        self::assertSame(30, $idleTimeout->defaultForRoles(['ROLE_SUPER_ADMIN']));
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function rolesNoSettingCanReach(): iterable
    {
        yield 'no roles' => [[]];
        yield 'an unrelated role' => [['ROLE_KIOSK']];
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('rolesNoSettingCanReach')]
    public function test_the_site_setting_is_not_read_for_a_user_no_setting_can_apply_to(array $roles): void
    {
        $registry = $this->createMock(ManagerRegistry::class);
        $registry->expects(self::never())->method('getManagerForClass');
        $idleTimeout = new IdleTimeout(new RoleHierarchy(AdminRoles::HIERARCHY), 30, IdleTimeout::DEFAULT_ROLES, new IdleTimeoutSiteSetting(new SiteConfigParameterRepository($registry)));

        self::assertNull($idleTimeout->defaultForRoles($roles));
    }

    private static function idleTimeout(int|string|null $default): IdleTimeout
    {
        return new IdleTimeout(new RoleHierarchy(AdminRoles::HIERARCHY), $default);
    }
}
