<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Security;

enum RoleLevel: string
{
    case User = 'user';
    case Editor = 'editor';
    case EditorAndUserAdmin = 'editor-users';
    case ContentAdmin = 'content';
    case UserAdmin = 'users';
    case ContentAndUserAdmin = 'content-users';
    case Admin = 'admin';
    case AdminAndUserAdmin = 'admin-users';
    case SuperAdmin = 'super';

    /**
     * @param array<string> $roles
     */
    public static function ofReachedRoles(array $roles): self
    {
        $isUserAdmin = \in_array(AdminRoles::USER_ADMIN, $roles, true);

        return match (true) {
            \in_array(AdminRoles::SUPER_ADMIN, $roles, true) => self::SuperAdmin,
            \in_array(AdminRoles::ADMIN, $roles, true) => $isUserAdmin ? self::AdminAndUserAdmin : self::Admin,
            \in_array(AdminRoles::CMS_ADMIN, $roles, true) => $isUserAdmin ? self::ContentAndUserAdmin : self::ContentAdmin,
            \in_array(AdminRoles::CMS_EDITOR, $roles, true) => $isUserAdmin ? self::EditorAndUserAdmin : self::Editor,
            default => $isUserAdmin ? self::UserAdmin : self::User,
        };
    }
}
