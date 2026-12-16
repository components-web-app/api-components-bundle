<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Helper\HealthCheck\Content;

use Silverback\ApiComponentsBundle\ApiResource\ContentHealthReport;
use Silverback\ApiComponentsBundle\Repository\Report\ContentHealthReportRepository;

class InMemoryContentHealthReportRepository extends ContentHealthReportRepository
{
    private ?ContentHealthReport $report = null;
    private ?ContentHealthReport $notified = null;

    public function __construct()
    {
    }

    public function save(ContentHealthReport $report): void
    {
        $this->report = $report;
    }

    public function markNotified(ContentHealthReport $report): void
    {
        $this->report ??= $report;
        $this->notified = $report;
    }

    public function fetchNotified(): ?ContentHealthReport
    {
        return $this->notified;
    }

    public function fetch(): ?ContentHealthReport
    {
        return $this->report;
    }

    public function clear(): void
    {
        $this->report = null;
        $this->notified = null;
    }
}
