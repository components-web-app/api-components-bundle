<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Repository\Report;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Silverback\ApiComponentsBundle\ApiResource\OrphanedResourceReport;
use Silverback\ApiComponentsBundle\Entity\Report\OrphanedResourceReportRecord;

/**
 * @internal
 *
 * @extends ServiceEntityRepository<OrphanedResourceReportRecord>
 */
class OrphanedResourceReportRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, OrphanedResourceReportRecord::class);
    }

    public function save(OrphanedResourceReport $report): void
    {
        $record = $this->find(OrphanedResourceReportRecord::ID);
        if (null === $record) {
            $record = new OrphanedResourceReportRecord();
            $this->getEntityManager()->persist($record);
        }
        $record->update($report);
        $this->getEntityManager()->flush();
    }

    public function markNotified(OrphanedResourceReport $report): void
    {
        $record = $this->find(OrphanedResourceReportRecord::ID);
        if (null === $record) {
            $record = new OrphanedResourceReportRecord();
            $record->update($report);
            $this->getEntityManager()->persist($record);
        }
        $record->markNotified($report);
        $this->getEntityManager()->flush();
    }

    public function fetchNotified(): ?OrphanedResourceReport
    {
        return $this->find(OrphanedResourceReportRecord::ID)?->toNotifiedReport();
    }

    public function fetch(): ?OrphanedResourceReport
    {
        return $this->find(OrphanedResourceReportRecord::ID)?->toReport();
    }

    public function clear(): void
    {
        $record = $this->find(OrphanedResourceReportRecord::ID);
        if (null === $record) {
            return;
        }
        $this->getEntityManager()->remove($record);
        $this->getEntityManager()->flush();
    }
}
