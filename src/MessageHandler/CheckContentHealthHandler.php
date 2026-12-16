<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\MessageHandler;

use Cwa\ApiBundle\ApiResource\ContentHealthReport;
use Cwa\ApiBundle\Helper\HealthCheck\Content\ContentOrphanNotificationResult;
use Cwa\ApiBundle\Helper\HealthCheck\Content\ContentOrphanReportChange;
use Cwa\ApiBundle\Helper\HealthCheck\Content\ContentOrphanScanner;
use Cwa\ApiBundle\Message\CheckContentHealthMessage;
use Cwa\ApiBundle\Repository\Report\ContentHealthReportRepository;

final class CheckContentHealthHandler
{
    public function __construct(
        private readonly ContentOrphanScanner $detector,
        private readonly ContentHealthReportRepository $reports,
    ) {
    }

    public function __invoke(CheckContentHealthMessage $message): void
    {
        $this->scan();
    }

    public function scan(): ContentHealthReport
    {
        return $this->scanAndCompare()->report;
    }

    public function scanAndCompare(): ContentOrphanReportChange
    {
        $report = $this->detector->detect();
        $this->reports->save($report);

        return new ContentOrphanReportChange($report, $this->reports->fetchNotified());
    }

    public function recordNotification(ContentOrphanReportChange $change, ContentOrphanNotificationResult $result): void
    {
        if ($result->advancesBaseline()) {
            $this->reports->markNotified($change->report);
        }
    }
}
