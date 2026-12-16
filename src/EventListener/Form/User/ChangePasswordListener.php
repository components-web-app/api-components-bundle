<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\EventListener\Form\User;

use Cwa\ApiBundle\Entity\User\AbstractUser;
use Cwa\ApiBundle\EventListener\Form\EntityPersistFormListener;
use Cwa\ApiBundle\Form\Type\User\ChangePasswordType;

/**
 * @author Daniel West <daniel@silverback.is>
 */
final class ChangePasswordListener extends EntityPersistFormListener
{
    public function __construct()
    {
        parent::__construct(ChangePasswordType::class, AbstractUser::class);
    }
}
