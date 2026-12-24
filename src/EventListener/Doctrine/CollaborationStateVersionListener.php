<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\EventListener\Doctrine;

use Cwa\ApiBundle\Entity\Core\AbstractComponent;
use Cwa\ApiBundle\Entity\Core\AbstractPageData;
use Cwa\ApiBundle\Entity\Core\CollaborationState;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\UnitOfWork;

final class CollaborationStateVersionListener
{
    public function onFlush(OnFlushEventArgs $eventArgs): void
    {
        $entityManager = $eventArgs->getObjectManager();
        $unitOfWork = $entityManager->getUnitOfWork();
        foreach ([...$unitOfWork->getScheduledEntityInsertions(), ...$unitOfWork->getScheduledEntityUpdates()] as $state) {
            if (!$state instanceof CollaborationState || !$state->savedWithContent()) {
                continue;
            }
            $resource = $state->owner();
            if (null === $resource) {
                continue;
            }
            $version = self::versionAfterFlush($unitOfWork, $resource);
            if ($version === $state->getForVersion()) {
                continue;
            }
            $state->setForVersion($version);
            $unitOfWork->recomputeSingleEntityChangeSet($entityManager->getClassMetadata(CollaborationState::class), $state);
        }
    }

    private static function versionAfterFlush(UnitOfWork $unitOfWork, AbstractComponent|AbstractPageData $resource): int
    {
        if ($unitOfWork->isScheduledForInsert($resource)) {
            return 1;
        }
        $version = $resource->getResourceVersion();

        return $unitOfWork->isScheduledForUpdate($resource) ? $version + 1 : $version;
    }
}
