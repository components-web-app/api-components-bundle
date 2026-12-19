<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Security;

use Cwa\ApiBundle\Security\AdminRoles;
use Cwa\ApiBundle\Security\RoleLevel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Role\RoleHierarchy;

final class RoleLevelTest extends TestCase
{
    /**
     * @param list<string> $roles
     */
    #[DataProvider('levels')]
    public function test_a_user_has_the_one_level_of_the_highest_roles_they_reach(string $level, array $roles): void
    {
        self::assertSame($level, RoleLevel::ofReachedRoles((new RoleHierarchy(AdminRoles::HIERARCHY))->getReachableRoleNames($roles))->value);
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function levels(): iterable
    {
        yield 'no roles' => ['user', []];
        yield 'a user' => ['user', ['ROLE_USER']];
        yield 'an extension role' => ['user', ['ROLE_SHOP']];
        yield 'an editor' => ['editor', ['ROLE_CMS_EDITOR']];
        yield 'an editor and user admin' => ['editor-users', ['ROLE_USER_ADMIN', 'ROLE_CMS_EDITOR']];
        yield 'a content admin' => ['content', ['ROLE_CMS_ADMIN']];
        yield 'a user admin' => ['users', ['ROLE_USER_ADMIN']];
        yield 'a content and user admin' => ['content-users', ['ROLE_CMS_ADMIN', 'ROLE_USER_ADMIN']];
        yield 'an admin' => ['admin', ['ROLE_ADMIN']];
        yield 'an admin and user admin' => ['admin-users', ['ROLE_ADMIN', 'ROLE_USER_ADMIN']];
        yield 'a super admin' => ['super', ['ROLE_SUPER_ADMIN']];
    }
}
