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

use Silverback\ApiComponentsBundle\ApiResource\ContentHealthReport;
use Silverback\ApiComponentsBundle\Helper\HealthCheck\Content\ContentOrphanNotificationResult;
use Silverback\ApiComponentsBundle\Helper\HealthCheck\Content\ContentOrphanReportChange;
use Silverback\ApiComponentsBundle\Helper\HealthCheck\Content\ContentOrphanScanner;
use Silverback\ApiComponentsBundle\Message\CheckContentHealthMessage;
use Silverback\ApiComponentsBundle\Repository\Report\ContentHealthReportRepository;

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
