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

use Silverback\ApiComponentsBundle\ApiResource\UploadableHealthReport;
use Silverback\ApiComponentsBundle\Helper\HealthCheck\Uploadable\UploadableHealthChecker;
use Silverback\ApiComponentsBundle\Message\CheckUploadableHealthMessage;
use Silverback\ApiComponentsBundle\Repository\Report\UploadableHealthReportRepository;

final class CheckUploadableHealthHandler
{
    public function __construct(
        private readonly UploadableHealthChecker $detector,
        private readonly UploadableHealthReportRepository $reports,
    ) {
    }

    public function __invoke(CheckUploadableHealthMessage $message): void
    {
        $this->scan();
    }

    public function scan(): UploadableHealthReport
    {
        $report = $this->detector->detect();
        $this->reports->save($report);

        return $report;
    }
}
