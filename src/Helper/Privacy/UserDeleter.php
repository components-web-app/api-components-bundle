<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Helper\Privacy;

use Cwa\ApiBundle\Entity\User\AbstractUser;
use Cwa\ApiBundle\Helper\Session\SignOutEverywhere;
use Cwa\ApiBundle\Helper\User\ActiveSuperAdmins;
use Doctrine\ORM\EntityManagerInterface;

final readonly class UserDeleter
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ActiveSuperAdmins $activeSuperAdmins,
        private SignOutEverywhere $signOutEverywhere,
    ) {
    }

    public function delete(AbstractUser $user): bool
    {
        if (!$this->activeSuperAdmins->includedWhenLoaded($user, $this->entityManager)) {
            $this->remove($user);

            return true;
        }

        return $this->entityManager->getConnection()->transactional(function () use ($user): bool {
            if ($this->activeSuperAdmins->lockAndCheckIsLast($user)) {
                return false;
            }
            $this->remove($user);

            return true;
        });
    }

    private function remove(AbstractUser $user): void
    {
        $this->signOutEverywhere->signOut($user);
        $this->entityManager->remove($user);
        $this->entityManager->flush();
    }
}
