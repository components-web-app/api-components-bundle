<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\EventListener\TwoFactor;

use Cwa\ApiBundle\Entity\User\AbstractUser;
use Doctrine\ORM\Event\OnFlushEventArgs;

final readonly class PasswordChangeListener
{
    public function onFlush(OnFlushEventArgs $eventArgs): void
    {
        $manager = $eventArgs->getObjectManager();
        $unitOfWork = $manager->getUnitOfWork();
        foreach ($unitOfWork->getScheduledEntityUpdates() as $entity) {
            if (!$entity instanceof AbstractUser || !isset($unitOfWork->getEntityChangeSet($entity)['password'])) {
                continue;
            }
            $entity->bumpTwoFactorStamp();
            $unitOfWork->recomputeSingleEntityChangeSet($manager->getClassMetadata($entity::class), $entity);
        }
    }
}
