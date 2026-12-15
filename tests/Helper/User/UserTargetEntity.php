<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Helper\User;

use Doctrine\ORM\Tools\ResolveTargetEntityListener;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;

final class UserTargetEntity
{
    public static function listener(): ResolveTargetEntityListener
    {
        $listener = new ResolveTargetEntityListener();
        $listener->addResolveTargetEntity(AbstractUser::class, User::class, []);

        return $listener;
    }
}
