<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Helper\HealthCheck\Uploadable;

use Silverback\ApiComponentsBundle\ApiResource\UploadableHealthReport;
use Silverback\ApiComponentsBundle\Repository\Report\UploadableHealthReportRepository;

class InMemoryUploadableHealthReportRepository extends UploadableHealthReportRepository
{
    private ?UploadableHealthReport $report = null;

    public function __construct()
    {
    }

    public function save(UploadableHealthReport $report): void
    {
        $this->report = $report;
    }

    public function fetch(): ?UploadableHealthReport
    {
        return $this->report;
    }

    public function clear(): void
    {
        $this->report = null;
    }
}
