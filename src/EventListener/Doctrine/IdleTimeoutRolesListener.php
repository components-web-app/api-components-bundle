<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\EventListener\Doctrine;

use Cwa\ApiBundle\Entity\User\AbstractUser;
use Cwa\ApiBundle\Helper\Session\IdleTimeout;
use Doctrine\ORM\Event\OnFlushEventArgs;

final readonly class IdleTimeoutRolesListener
{
    public function __construct(private IdleTimeout $idleTimeout)
    {
    }

    public function onFlush(OnFlushEventArgs $eventArgs): void
    {
        $entityManager = $eventArgs->getObjectManager();
        $unitOfWork = $entityManager->getUnitOfWork();
        foreach ($unitOfWork->getScheduledEntityUpdates() as $user) {
            if (!$user instanceof AbstractUser || null === $user->getIdleTimeoutMinutes()) {
                continue;
            }
            $changeSet = $unitOfWork->getEntityChangeSet($user);
            if (!isset($changeSet['roles']) || \array_key_exists('idleTimeoutMinutes', $changeSet)) {
                continue;
            }
            if ($this->idleTimeout->defaultForRoles($changeSet['roles'][0]) === $this->idleTimeout->defaultForRoles($changeSet['roles'][1])) {
                continue;
            }
            $user->setIdleTimeoutMinutes(null);
            $unitOfWork->recomputeSingleEntityChangeSet($entityManager->getClassMetadata($user::class), $user);
        }
    }
}
