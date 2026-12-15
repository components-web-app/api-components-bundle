<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Helper\TwoFactor;

use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Entity\Core\SiteConfigParameter;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorPolicy;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorSetupSkip;
use Silverback\ApiComponentsBundle\Security\AdminRoles;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Security\Core\Role\RoleHierarchy;

#[CoversClass(TwoFactorSetupSkip::class)]
#[CoversClass(TwoFactorPolicy::class)]
final class TwoFactorSetupSkipTest extends TestCase
{
    private const string NOW = '2026-12-11 12:00:00';

    /**
     * @return iterable<string, array{mixed, int|string|null}>
     */
    public static function siteSettingValues(): iterable
    {
        yield 'never' => ['never', 'never'];
        yield 'zero' => ['0', 0];
        yield 'a week' => ['7', 7];
        yield 'a year' => ['365', 365];
        yield 'leading zeros' => ['007', 7];
        yield 'more than a year' => ['366', null];
        yield 'four digits' => ['0030', null];
        yield 'a fraction' => ['7.5', null];
        yield 'a sign' => ['+7', null];
        yield 'a trailing newline' => ["7\n", null];
        yield 'never in capitals' => ['NEVER', null];
        yield 'empty' => ['', null];
        yield 'null' => [null, null];
        yield 'an integer' => [7, null];
        yield 'a list' => [['7'], null];
    }

    #[DataProvider('siteSettingValues')]
    public function test_only_whole_days_in_range_or_never_are_a_setting(mixed $value, int|string|null $setting): void
    {
        self::assertSame($setting, TwoFactorSetupSkip::parse($value));
    }

    /**
     * @return iterable<string, array{int|string|null, ?string, ?int}>
     */
    public static function effectiveDays(): iterable
    {
        yield 'the configured days' => [30, null, 30];
        yield 'configured as a string' => ['14', null, 14];
        yield 'configured zero' => [0, null, 0];
        yield 'configured never' => [null, null, null];
        yield 'configured empty' => ['', null, null];
        yield 'a site setting of days' => [30, '7', 7];
        yield 'a site setting of zero' => [30, '0', 0];
        yield 'a site setting of never' => [0, 'never', null];
        yield 'an invalid site setting' => [14, 'soon', 14];
    }

    #[DataProvider('effectiveDays')]
    public function test_a_site_setting_replaces_the_configured_days(int|string|null $configured, ?string $siteSetting, ?int $days): void
    {
        $skip = $this->skip($configured, $siteSetting);

        self::assertSame($days, $skip->days());
        self::assertSame(0 !== $days, $skip->isAllowed());
    }

    /**
     * @return iterable<string, array{int|string}>
     */
    public static function invalidConfiguredDays(): iterable
    {
        yield 'negative' => [-1];
        yield 'words' => ['thirty'];
        yield 'a fraction' => ['1.5'];
    }

    #[DataProvider('invalidConfiguredDays')]
    public function test_configured_days_that_are_not_whole_days_from_zero_are_refused(int|string $days): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('silverback_api_components.two_factor.setup_skip_days must be a whole number of days from 0, or empty for a skip that never ends, got "%s".', $days));

        $this->skip($days, null);
    }

    public function test_a_skip_lasts_the_effective_days_from_when_it_was_made(): void
    {
        $user = self::skippedUser('2026-12-04 12:00:01');

        self::assertSame(['until' => '2026-12-11T12:00:01+00:00'], $this->skip(7, null)->status($user));
        self::assertTrue($this->skip(7, null)->isInForce($user));
        self::assertNull($this->skip(7, null, '2026-12-11 12:00:01')->status($user));
        self::assertFalse($this->skip(7, null, '2026-12-11 12:00:01')->isInForce($user));
        self::assertNull($this->skip(30, '6')->status($user));
        self::assertNull($this->skip(30, '0')->status(self::skippedUser(self::NOW)));
        self::assertSame(['until' => null], $this->skip(0, 'never')->status($user));
        self::assertSame(['until' => null], $this->skip(null, null)->status(self::skippedUser('2020-01-01 00:00:00')));
    }

    public function test_no_skip_is_in_force_without_a_skip_or_once_two_factor_is_on(): void
    {
        $neverSkipped = new User('user', 'user@example.com');
        $enrolled = self::skippedUser(self::NOW)->setTwoFactorEnabled(true);
        $registry = $this->createMock(ManagerRegistry::class);
        $registry->expects(self::never())->method('getManagerForClass');
        $skip = new TwoFactorSetupSkip($registry, new MockClock(self::NOW), null);

        self::assertNull($skip->status($neverSkipped));
        self::assertNull($skip->status($enrolled));
    }

    public function test_the_site_setting_is_read_once_until_reset(): void
    {
        $manager = $this->createMock(ObjectManager::class);
        $manager->expects(self::exactly(2))->method('find')->with(SiteConfigParameter::class, TwoFactorSetupSkip::SITE_CONFIG_KEY)
            ->willReturnOnConsecutiveCalls((new SiteConfigParameter())->setKey(TwoFactorSetupSkip::SITE_CONFIG_KEY)->setValue('never'), null);
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($manager);
        $skip = new TwoFactorSetupSkip($registry, new MockClock(), 30);

        self::assertSame([null, null], [$skip->days(), $skip->days()]);
        $skip->reset();
        self::assertSame([30, 30], [$skip->days(), $skip->days()]);
    }

    public function test_a_row_of_another_class_or_no_manager_is_no_setting(): void
    {
        $manager = $this->createStub(ObjectManager::class);
        $manager->method('find')->willReturn(new User());
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($manager);
        $noManager = $this->createStub(ManagerRegistry::class);
        $noManager->method('getManagerForClass')->willReturn(null);

        self::assertSame(12, (new TwoFactorSetupSkip($registry, new MockClock(), 12))->days());
        self::assertSame(12, (new TwoFactorSetupSkip($noManager, new MockClock(), 12))->days());
    }

    public function test_the_default_is_thirty_days(): void
    {
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn(null);

        self::assertSame(30, (new TwoFactorSetupSkip($registry, new MockClock()))->days());
    }

    public function test_a_required_user_is_not_required_now_while_a_skip_is_in_force(): void
    {
        $skipping = self::skippedUser('2026-12-10 12:00:00')->setRoles(['ROLE_ADMIN']);
        $expired = self::skippedUser('2026-12-01 12:00:00')->setRoles(['ROLE_ADMIN']);
        $policy = self::policy($this->skip(7, null));

        self::assertTrue($policy->isRequired($skipping));
        self::assertFalse($policy->isRequiredNow($skipping));
        self::assertTrue($policy->isRequiredNow($expired));
        self::assertFalse($policy->isRequiredNow(self::skippedUser('2026-12-10 12:00:00')));
        self::assertTrue(self::policy(null)->isRequiredNow($skipping));
        self::assertSame(['until' => '2026-12-17T12:00:00+00:00'], $policy->setupSkip($skipping));
        self::assertNull(self::policy(null)->setupSkip($skipping));
    }

    public function test_only_a_required_user_without_two_factor_may_skip_and_only_when_the_days_allow_it(): void
    {
        $admin = (new User('admin', 'admin@example.com'))->setRoles(['ROLE_ADMIN']);
        $policy = self::policy($this->skip(7, null));

        self::assertTrue($policy->canSkipSetup($admin));
        self::assertFalse($policy->canSkipSetup(new User('user', 'user@example.com')));
        self::assertFalse($policy->canSkipSetup((new User('enrolled', 'enrolled@example.com'))->setRoles(['ROLE_ADMIN'])->setTwoFactorEnabled(true)));
        self::assertFalse(self::policy($this->skip(7, '0'))->canSkipSetup($admin));
        self::assertFalse(self::policy(null)->canSkipSetup($admin));
        self::assertSame(7, $policy->setupSkipDays());
        self::assertNull(self::policy($this->skip(null, null))->setupSkipDays());
        self::assertSame(0, self::policy(null)->setupSkipDays());
    }

    public function test_with_the_deadline_enforced_a_user_may_skip_again_only_while_the_first_skip_is_in_force(): void
    {
        $admin = (new User('admin', 'admin@example.com'))->setRoles(['ROLE_ADMIN']);
        $skipping = self::skippedUser('2026-12-10 12:00:00')->setRoles(['ROLE_ADMIN']);
        $ended = self::skippedUser('2026-12-04 12:00:00')->setRoles(['ROLE_ADMIN']);

        self::assertSame([true, true, false], array_map(self::policy($this->skip(7, null, deadline: true))->canSkipSetup(...), [$admin, $skipping, $ended]));
        self::assertSame([true, true, true], array_map(self::policy($this->skip(7, null))->canSkipSetup(...), [$admin, $skipping, $ended]));
        self::assertTrue(self::policy($this->skip(7, '30', deadline: true))->canSkipSetup($ended));
        self::assertTrue(self::policy($this->skip(7, 'never', deadline: true))->canSkipSetup(self::skippedUser('2020-01-01 00:00:00')->setRoles(['ROLE_ADMIN'])));
        self::assertFalse(self::policy($this->skip(0, null, deadline: true))->canSkipSetup($admin));
        self::assertFalse($this->skip(7, '0', deadline: true)->canSkip($skipping));
    }

    public function test_the_deadline_is_not_enforced_unless_configured(): void
    {
        self::assertTrue($this->skip(7, null, deadline: true)->isDeadlineEnforced());
        self::assertTrue(self::policy($this->skip(7, null, deadline: true))->isSetupSkipDeadlineEnforced());
        self::assertFalse($this->skip(7, null)->isDeadlineEnforced());
        self::assertFalse(self::policy($this->skip(7, null))->isSetupSkipDeadlineEnforced());
        self::assertFalse(self::policy(null)->isSetupSkipDeadlineEnforced());
        $registry = $this->createStub(ManagerRegistry::class);
        self::assertFalse((new TwoFactorSetupSkip($registry, new MockClock()))->isDeadlineEnforced());
    }

    private static function policy(?TwoFactorSetupSkip $skip): TwoFactorPolicy
    {
        return new TwoFactorPolicy(new RoleHierarchy(AdminRoles::HIERARCHY), [AdminRoles::CMS_EDITOR], true, 30, false, true, $skip);
    }

    private static function skippedUser(string $at): User
    {
        return (new User('user', 'user@example.com'))->setTwoFactorSetupSkippedAt(new \DateTimeImmutable($at, new \DateTimeZone('UTC')));
    }

    private function skip(int|string|null $configured, ?string $siteSetting, string $now = self::NOW, bool $deadline = false): TwoFactorSetupSkip
    {
        $manager = $this->createStub(ObjectManager::class);
        $manager->method('find')->willReturn(null === $siteSetting ? null : (new SiteConfigParameter())->setKey(TwoFactorSetupSkip::SITE_CONFIG_KEY)->setValue($siteSetting));
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($manager);

        return new TwoFactorSetupSkip($registry, new MockClock($now, 'UTC'), $configured, $deadline);
    }
}
