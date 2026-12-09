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
use Silverback\ApiComponentsBundle\Security\AdminRoles;
use Silverback\ApiComponentsBundle\Security\Session\IdleTimeout;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Symfony\Component\Security\Core\Role\RoleHierarchy;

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

    public function test_idle_means_strictly_longer_than_the_limit_since_the_jwt_expired(): void
    {
        $user = (new User())->setRoles(['ROLE_CMS_ADMIN']);
        $idleTimeout = self::idleTimeout(30);

        self::assertSame([false, false, true], [
            $idleTimeout->isIdle($user, 1000, 1000 + 1799),
            $idleTimeout->isIdle($user, 1000, 1000 + 1800),
            $idleTimeout->isIdle($user, 1000, 1000 + 1801),
        ]);
        self::assertFalse($idleTimeout->isIdle((new User())->setRoles(['ROLE_USER']), 0, 1000000));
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
