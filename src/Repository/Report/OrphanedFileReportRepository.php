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
use Silverback\ApiComponentsBundle\ApiResource\OrphanedFileReport;
use Silverback\ApiComponentsBundle\Entity\Report\OrphanedFileReportRecord;

/**
 * @internal
 *
 * @extends ServiceEntityRepository<OrphanedFileReportRecord>
 */
class OrphanedFileReportRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, OrphanedFileReportRecord::class);
    }

    public function save(OrphanedFileReport $report): void
    {
        $record = $this->find(OrphanedFileReportRecord::ID);
        if (null === $record) {
            $record = new OrphanedFileReportRecord();
            $this->getEntityManager()->persist($record);
        }
        $record->update($report);
        $this->getEntityManager()->flush();
    }

    public function fetch(): ?OrphanedFileReport
    {
        return $this->find(OrphanedFileReportRecord::ID)?->toReport();
    }

    public function clear(): void
    {
        $record = $this->find(OrphanedFileReportRecord::ID);
        if (null === $record) {
            return;
        }
        $this->getEntityManager()->remove($record);
        $this->getEntityManager()->flush();
    }
}
