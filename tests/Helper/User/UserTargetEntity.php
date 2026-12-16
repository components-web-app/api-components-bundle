<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Helper\User;

use Cwa\ApiBundle\Entity\User\AbstractUser;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\User;
use Doctrine\ORM\Tools\ResolveTargetEntityListener;

final class UserTargetEntity
{
    public static function listener(): ResolveTargetEntityListener
    {
        $listener = new ResolveTargetEntityListener();
        $listener->addResolveTargetEntity(AbstractUser::class, User::class, []);

        return $listener;
    }
}
