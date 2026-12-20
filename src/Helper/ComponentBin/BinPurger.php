<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Helper\ComponentBin;

use Cwa\ApiBundle\Entity\Core\ComponentPosition;
use Cwa\ApiBundle\Helper\OrphanedResourceHelper;
use Cwa\ApiBundle\Repository\Core\ComponentPositionRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Clock\ClockInterface;

final readonly class BinPurger
{
    public function __construct(
        private ManagerRegistry $registry,
        private ComponentPositionRepository $repository,
        private OrphanedResourceHelper $orphanedResourceHelper,
        private BinRetention $retention,
        private ClockInterface $clock,
    ) {
    }

    public function purge(): int
    {
        $entityManager = $this->registry->getManagerForClass(ComponentPosition::class);
        \assert($entityManager instanceof EntityManagerInterface);
        $deleted = 0;
        foreach ($this->repository->findIdsBinnedBefore($this->retention->cutoff($this->clock->now())) as $id) {
            $position = $this->repository->find($id);
            if (null === $position || !$position->isBinned()) {
                continue;
            }
            $entityManager->remove($position);
            $this->orphanedResourceHelper->handleRemovedComponentPosition($position);
            $entityManager->flush();
            $entityManager->clear();
            ++$deleted;
        }

        return $deleted;
    }
}
