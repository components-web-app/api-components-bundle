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

use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Entity\Core\SiteConfigParameter;
use Silverback\ApiComponentsBundle\Security\Session\IdleTimeout;
use Silverback\ApiComponentsBundle\Security\Session\IdleTimeoutSiteSetting;

final class IdleTimeoutSiteSettingTest extends TestCase
{
    use SessionDatabaseTrait;

    /**
     * @return iterable<string, array{mixed, int|string|null}>
     */
    public static function values(): iterable
    {
        yield 'off' => ['off', 'off'];
        yield 'five minutes' => ['5', 5];
        yield 'a day' => ['1440', 1440];
        yield 'leading zeros' => ['0030', 30];
        yield 'four minutes' => ['4', null];
        yield 'more than a day' => ['1441', null];
        yield 'five digits' => ['00030', null];
        yield 'zero' => ['0', null];
        yield 'a fraction' => ['7.5', null];
        yield 'a sign' => ['+30', null];
        yield 'a trailing newline' => ["30\n", null];
        yield 'words' => ['thirty', null];
        yield 'off in capitals' => ['OFF', null];
        yield 'empty' => ['', null];
        yield 'null' => [null, null];
        yield 'an integer' => [30, null];
        yield 'a list' => [['30'], null];
    }

    #[DataProvider('values')]
    public function test_only_whole_minutes_in_range_or_off_are_a_setting(mixed $value, int|string|null $setting): void
    {
        self::assertSame($setting, IdleTimeoutSiteSetting::parse($value));
    }

    /**
     * @return iterable<string, array{mixed, ?list<string>}>
     */
    public static function roleValues(): iterable
    {
        yield 'everyone signed in' => ['ROLE_USER', ['ROLE_USER']];
        yield 'two roles' => ['ROLE_CMS_ADMIN,ROLE_USER_ADMIN', ['ROLE_CMS_ADMIN', 'ROLE_USER_ADMIN']];
        yield 'spaces around items' => [" ROLE_SUPER_ADMIN ,\tROLE_ADMIN ", ['ROLE_SUPER_ADMIN', 'ROLE_ADMIN']];
        yield 'a duplicate' => ['ROLE_CMS_EDITOR,ROLE_CMS_EDITOR,ROLE_USER', ['ROLE_CMS_EDITOR', 'ROLE_USER']];
        yield 'an unknown role' => ['ROLE_CMS_ADMIN,ROLE_OTHER', null];
        yield 'a role in lower case' => ['role_user', null];
        yield 'empty' => ['', null];
        yield 'an empty item' => ['ROLE_CMS_ADMIN,,ROLE_USER', null];
        yield 'null' => [null, null];
        yield 'a list' => [['ROLE_USER'], null];
    }

    /**
     * @param ?list<string> $roles
     */
    #[DataProvider('roleValues')]
    public function test_only_a_comma_separated_list_of_allowed_roles_is_a_roles_setting(mixed $value, ?array $roles): void
    {
        self::assertSame($roles, IdleTimeoutSiteSetting::parseRoles($value));
    }

    public function test_both_stored_settings_are_read(): void
    {
        $this->setUpSessionDatabase();
        $this->entityManager->persist((new SiteConfigParameter())->setKey(IdleTimeout::SITE_CONFIG_KEY)->setValue('45'));
        $this->entityManager->persist((new SiteConfigParameter())->setKey(IdleTimeout::SITE_CONFIG_ROLES_KEY)->setValue('ROLE_USER'));
        $this->entityManager->persist((new SiteConfigParameter())->setKey('other')->setValue('ROLE_ADMIN'));
        $this->entityManager->flush();
        $this->entityManager->clear();
        $setting = new IdleTimeoutSiteSetting($this->registry);

        self::assertSame([45, ['ROLE_USER']], [$setting->setting(), $setting->roles()]);
    }

    public function test_no_stored_setting_is_none(): void
    {
        $this->setUpSessionDatabase();
        $this->entityManager->persist((new SiteConfigParameter())->setKey('other')->setValue('45'));
        $this->entityManager->flush();
        $setting = new IdleTimeoutSiteSetting($this->registry);

        self::assertSame([null, null], [$setting->setting(), $setting->roles()]);
    }

    public function test_both_settings_are_read_once_until_reset(): void
    {
        $this->setUpSessionDatabase();
        $this->entityManager->persist((new SiteConfigParameter())->setKey(IdleTimeout::SITE_CONFIG_KEY)->setValue('off'));
        $this->entityManager->persist((new SiteConfigParameter())->setKey(IdleTimeout::SITE_CONFIG_ROLES_KEY)->setValue('ROLE_ADMIN'));
        $this->entityManager->flush();
        $setting = new IdleTimeoutSiteSetting($this->registry);
        $before = [$setting->setting(), $setting->roles()];
        $this->entityManager->getConnection()->executeStatement('DELETE FROM _acb_site_config_parameter');

        self::assertSame([['off', ['ROLE_ADMIN']], ['off', ['ROLE_ADMIN']]], [$before, [$setting->setting(), $setting->roles()]]);
        $setting->reset();
        self::assertSame([null, null], [$setting->roles(), $setting->setting()]);
    }

    public function test_a_manager_that_is_not_an_entity_manager_is_none(): void
    {
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($this->createStub(ObjectManager::class));
        $setting = new IdleTimeoutSiteSetting($registry);

        self::assertSame([null, null], [$setting->setting(), $setting->roles()]);
    }

    public function test_no_manager_is_none(): void
    {
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn(null);
        $setting = new IdleTimeoutSiteSetting($registry);

        self::assertSame([null, null], [$setting->roles(), $setting->setting()]);
    }
}
