<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\MessageHandler;

use Silverback\ApiComponentsBundle\ApiResource\OrphanedResourceReport;
use Silverback\ApiComponentsBundle\Helper\OrphanedResource\OrphanedResourceDetector;
use Silverback\ApiComponentsBundle\Helper\OrphanedResource\OrphanedResourceNotificationResult;
use Silverback\ApiComponentsBundle\Helper\OrphanedResource\OrphanedResourceReportChange;
use Silverback\ApiComponentsBundle\Message\ScanOrphanedResourcesMessage;
use Silverback\ApiComponentsBundle\Repository\Report\OrphanedResourceReportRepository;

final class ScanOrphanedResourcesHandler
{
    public function __construct(
        private readonly OrphanedResourceDetector $detector,
        private readonly OrphanedResourceReportRepository $reports,
    ) {
    }

    public function __invoke(ScanOrphanedResourcesMessage $message): void
    {
        $this->scan();
    }

    public function scan(): OrphanedResourceReport
    {
        return $this->scanAndCompare()->report;
    }

    public function scanAndCompare(): OrphanedResourceReportChange
    {
        $report = $this->detector->detect();
        $this->reports->save($report);

        return new OrphanedResourceReportChange($report, $this->reports->fetchNotified());
    }

    public function recordNotification(OrphanedResourceReportChange $change, OrphanedResourceNotificationResult $result): void
    {
        if ($result->advancesBaseline()) {
            $this->reports->markNotified($change->report);
        }
    }
}
