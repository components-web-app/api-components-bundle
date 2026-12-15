<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\MessageHandler;

use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\ApiResource\OrphanedResourceReport;
use Silverback\ApiComponentsBundle\Helper\OrphanedResource\OrphanedResourceDetector;
use Silverback\ApiComponentsBundle\Helper\OrphanedResource\OrphanedResourceScanner;
use Silverback\ApiComponentsBundle\Message\ScanOrphanedResourcesMessage;
use Silverback\ApiComponentsBundle\MessageHandler\ScanOrphanedResourcesHandler;
use Silverback\ApiComponentsBundle\Tests\Helper\OrphanedResource\InMemoryOrphanedResourceReportStore;

class ScanOrphanedResourcesHandlerTest extends TestCase
{
    public function test_the_message_runs_a_scan_that_leaves_the_last_notified_report_alone(): void
    {
        $store = new InMemoryOrphanedResourceReportStore();
        $report = new OrphanedResourceReport(new \DateTimeImmutable(), ['/g/1']);
        $detector = $this->createStub(OrphanedResourceDetector::class);
        $detector->method('detect')->willReturn($report);

        (new ScanOrphanedResourcesHandler(new OrphanedResourceScanner($detector, $store)))(new ScanOrphanedResourcesMessage());

        self::assertSame($report, $store->fetch());
        self::assertNull($store->fetchNotified());
    }
}
