<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\TwoFactor\EventListener;

use Doctrine\ORM\Event\OnFlushEventArgs;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;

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
