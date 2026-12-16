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
use Silverback\ApiComponentsBundle\ApiResource\ContentHealthReport;
use Silverback\ApiComponentsBundle\Entity\Report\ContentHealthReportRecord;

/**
 * @internal
 *
 * @extends ServiceEntityRepository<ContentHealthReportRecord>
 */
class ContentHealthReportRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ContentHealthReportRecord::class);
    }

    public function save(ContentHealthReport $report): void
    {
        $record = $this->find(ContentHealthReportRecord::ID);
        if (null === $record) {
            $record = new ContentHealthReportRecord();
            $this->getEntityManager()->persist($record);
        }
        $record->update($report);
        $this->getEntityManager()->flush();
    }

    public function markNotified(ContentHealthReport $report): void
    {
        $record = $this->find(ContentHealthReportRecord::ID);
        if (null === $record) {
            $record = new ContentHealthReportRecord();
            $record->update($report);
            $this->getEntityManager()->persist($record);
        }
        $record->markNotified($report);
        $this->getEntityManager()->flush();
    }

    public function fetchNotified(): ?ContentHealthReport
    {
        return $this->find(ContentHealthReportRecord::ID)?->toNotifiedReport();
    }

    public function fetch(): ?ContentHealthReport
    {
        return $this->find(ContentHealthReportRecord::ID)?->toReport();
    }

    public function clear(): void
    {
        $record = $this->find(ContentHealthReportRecord::ID);
        if (null === $record) {
            return;
        }
        $this->getEntityManager()->remove($record);
        $this->getEntityManager()->flush();
    }
}
