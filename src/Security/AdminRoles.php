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

final class AdminRoles
{
    public const string SUPER_ADMIN = 'ROLE_SUPER_ADMIN';
    public const string ADMIN = 'ROLE_ADMIN';
    public const string CMS_ADMIN = 'ROLE_CMS_ADMIN';
    public const string CMS_EDITOR = 'ROLE_CMS_EDITOR';
    public const string USER_ADMIN = 'ROLE_USER_ADMIN';
    public const string CMS_ADMIN_SECURITY = "is_granted('ROLE_CMS_ADMIN')";
    public const string CMS_EDITOR_SECURITY = "is_granted('ROLE_CMS_EDITOR')";
    public const string USER_ADMIN_SECURITY = "is_granted('ROLE_USER_ADMIN')";

    public const array HIERARCHY = [
        self::SUPER_ADMIN => [self::ADMIN, self::USER_ADMIN, 'ROLE_ALLOWED_TO_SWITCH'],
        self::ADMIN => [self::CMS_ADMIN],
        self::CMS_ADMIN => [self::CMS_EDITOR, 'ROLE_USER'],
        self::CMS_EDITOR => ['ROLE_USER'],
        self::USER_ADMIN => ['ROLE_USER'],
    ];
}
