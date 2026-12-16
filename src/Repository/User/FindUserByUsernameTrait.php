<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Repository\User;

use Cwa\ApiBundle\Entity\User\AbstractUser;
use Doctrine\ORM\NonUniqueResultException;

trait FindUserByUsernameTrait
{
    private function findUserByUsernameIn(UserRepositoryInterface $repository, string $username): ?AbstractUser
    {
        try {
            $user = $repository->loadUserByIdentifier($username);
        } catch (NonUniqueResultException) {
            return null;
        }

        return null !== $user && mb_strtolower((string) $user->getUsername()) === mb_strtolower(trim($username)) ? $user : null;
    }
}
