<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\EventListener\Doctrine;

use Doctrine\ORM\Event\PostUpdateEventArgs;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\RefreshToken\Storage\RefreshTokenStorageInterface;

/**
 * @author Daniel West <daniel@silverback.is>
 */
final readonly class UserSessionExpiryListener
{
    public function __construct(private RefreshTokenStorageInterface $storage)
    {
    }

    public function postUpdate(PostUpdateEventArgs $eventArgs): void
    {
        $user = $eventArgs->getObject();
        if (!$user instanceof AbstractUser) {
            return;
        }

        $changeSet = $eventArgs->getObjectManager()->getUnitOfWork()->getEntityChangeSet($user);
        if (isset($changeSet['password']) || (isset($changeSet['enabled']) && !$user->isEnabled())) {
            $this->storage->expireAll($user);
        }
    }
}
