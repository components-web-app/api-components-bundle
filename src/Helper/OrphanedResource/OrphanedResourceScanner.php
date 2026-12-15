<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Helper\OrphanedResource;

use Silverback\ApiComponentsBundle\ApiResource\OrphanedResourceReport;

final class OrphanedResourceScanner
{
    public function __construct(
        private readonly OrphanedResourceDetector $detector,
        private readonly OrphanedResourceReportStore $store,
    ) {
    }

    public function scan(): OrphanedResourceReport
    {
        return $this->scanAndCompare()->report;
    }

    public function scanAndCompare(): OrphanedResourceReportChange
    {
        $report = $this->detector->detect();
        $this->store->save($report);

        return new OrphanedResourceReportChange($report, $this->store->fetchNotified());
    }

    public function recordNotification(OrphanedResourceReportChange $change, OrphanedResourceNotificationResult $result): void
    {
        if ($result->advancesBaseline()) {
            $this->store->markNotified($change->report);
        }
    }
}
