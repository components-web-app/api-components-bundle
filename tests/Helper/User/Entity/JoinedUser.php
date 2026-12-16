<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Helper\User\Entity;

use Cwa\ApiBundle\Entity\User\AbstractUser;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\InheritanceType('JOINED')]
#[ORM\DiscriminatorMap(['user' => JoinedUser::class, 'staff' => JoinedStaffUser::class])]
class JoinedUser extends AbstractUser
{
}
