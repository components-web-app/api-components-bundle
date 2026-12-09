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
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;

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

    public function test_the_stored_setting_is_read(): void
    {
        $this->setUpSessionDatabase();
        $this->entityManager->persist((new SiteConfigParameter())->setKey(IdleTimeout::SITE_CONFIG_KEY)->setValue('45'));
        $this->entityManager->flush();
        $this->entityManager->clear();

        self::assertSame(45, (new IdleTimeoutSiteSetting($this->registry))->setting());
    }

    public function test_no_stored_setting_is_none(): void
    {
        $this->setUpSessionDatabase();
        $this->entityManager->persist((new SiteConfigParameter())->setKey('other')->setValue('45'));
        $this->entityManager->flush();

        self::assertNull((new IdleTimeoutSiteSetting($this->registry))->setting());
    }

    public function test_the_setting_is_read_once_until_reset(): void
    {
        $manager = $this->createMock(ObjectManager::class);
        $manager->expects(self::exactly(2))->method('find')->with(SiteConfigParameter::class, IdleTimeout::SITE_CONFIG_KEY)
            ->willReturnOnConsecutiveCalls((new SiteConfigParameter())->setKey(IdleTimeout::SITE_CONFIG_KEY)->setValue('off'), null);
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($manager);
        $setting = new IdleTimeoutSiteSetting($registry);

        self::assertSame(['off', 'off'], [$setting->setting(), $setting->setting()]);
        $setting->reset();
        self::assertSame([null, null], [$setting->setting(), $setting->setting()]);
    }

    public function test_a_row_of_another_class_is_none(): void
    {
        $manager = $this->createStub(ObjectManager::class);
        $manager->method('find')->willReturn(new User());
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($manager);

        self::assertNull((new IdleTimeoutSiteSetting($registry))->setting());
    }

    public function test_no_manager_is_none(): void
    {
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn(null);

        self::assertNull((new IdleTimeoutSiteSetting($registry))->setting());
    }
}
