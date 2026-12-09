<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Sso\EventListener;

use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\RefreshToken\Storage\RefreshTokenStorageInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final readonly class SsoOnlyListener
{
    public function __construct(
        private RefreshTokenStorageInterface $refreshTokens,
        private UserPasswordHasherInterface $passwordHasher,
    ) {
    }

    public function onFlush(OnFlushEventArgs $eventArgs): void
    {
        $manager = $eventArgs->getObjectManager();
        $unitOfWork = $manager->getUnitOfWork();
        foreach ($unitOfWork->getScheduledEntityUpdates() as $user) {
            if (!$user instanceof AbstractUser || !$user->isSsoOnly() || !isset($unitOfWork->getEntityChangeSet($user)['ssoOnly'])) {
                continue;
            }
            $user->setPassword($this->passwordHasher->hashPassword($user, bin2hex(random_bytes(32))));
            $user->bumpTwoFactorStamp();
            $unitOfWork->recomputeSingleEntityChangeSet($manager->getClassMetadata($user::class), $user);
        }
    }

    public function postUpdate(PostUpdateEventArgs $eventArgs): void
    {
        $user = $eventArgs->getObject();
        if (!$user instanceof AbstractUser || !$user->isSsoOnly()) {
            return;
        }
        if (isset($eventArgs->getObjectManager()->getUnitOfWork()->getEntityChangeSet($user)['ssoOnly'])) {
            $this->refreshTokens->expireAll($user);
        }
    }
}
