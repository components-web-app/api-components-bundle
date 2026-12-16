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
use Silverback\ApiComponentsBundle\ApiResource\UploadableHealthReport;
use Silverback\ApiComponentsBundle\Entity\Report\UploadableHealthReportRecord;

/**
 * @internal
 *
 * @extends ServiceEntityRepository<UploadableHealthReportRecord>
 */
class UploadableHealthReportRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, UploadableHealthReportRecord::class);
    }

    public function save(UploadableHealthReport $report): void
    {
        $record = $this->find(UploadableHealthReportRecord::ID);
        if (null === $record) {
            $record = new UploadableHealthReportRecord();
            $this->getEntityManager()->persist($record);
        }
        $record->update($report);
        $this->getEntityManager()->flush();
    }

    public function fetch(): ?UploadableHealthReport
    {
        return $this->find(UploadableHealthReportRecord::ID)?->toReport();
    }

    public function clear(): void
    {
        $record = $this->find(UploadableHealthReportRecord::ID);
        if (null === $record) {
            return;
        }
        $this->getEntityManager()->remove($record);
        $this->getEntityManager()->flush();
    }
}
