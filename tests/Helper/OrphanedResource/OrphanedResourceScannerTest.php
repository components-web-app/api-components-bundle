<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Helper\OrphanedResource;

use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\ApiResource\OrphanedResourceReport;
use Silverback\ApiComponentsBundle\Helper\OrphanedResource\OrphanedResourceDetector;
use Silverback\ApiComponentsBundle\Helper\OrphanedResource\OrphanedResourceNotificationResult;
use Silverback\ApiComponentsBundle\Helper\OrphanedResource\OrphanedResourceScanner;

class OrphanedResourceScannerTest extends TestCase
{
    private InMemoryOrphanedResourceReportStore $store;

    protected function setUp(): void
    {
        $this->store = new InMemoryOrphanedResourceReportStore();
    }

    public function test_a_scan_stores_the_report_and_leaves_the_last_notified_report_alone(): void
    {
        $report = $this->report(['/g/1']);

        self::assertSame($report, $this->scanner($report)->scan());
        self::assertSame($report, $this->store->fetch());
        self::assertNull($this->store->fetchNotified());
    }

    public function test_the_comparison_is_against_the_last_notified_report_not_the_stored_one(): void
    {
        $notified = $this->report(['/g/1']);
        $this->store->save($notified);
        $this->store->markNotified($notified);
        $this->store->save($this->report(['/g/1', '/g/2']));
        $report = $this->report(['/g/1', '/g/2']);

        $change = $this->scanner($report)->scanAndCompare();

        self::assertSame($report, $change->report);
        self::assertSame($notified, $change->baseline);
        self::assertTrue($change->hasChanged());
        self::assertSame(['componentGroups' => ['/g/2'], 'componentPositions' => [], 'components' => []], $change->getAdded());
        self::assertSame($report, $this->store->fetch());
    }

    public function test_without_a_last_notified_report_there_is_no_baseline_even_when_a_report_is_stored(): void
    {
        $this->store->save($this->report(['/g/1']));

        $change = $this->scanner($this->report(['/g/1']))->scanAndCompare();

        self::assertNull($change->baseline);
        self::assertTrue($change->hasChanged());
    }

    public function test_comparing_leaves_the_last_notified_report_alone(): void
    {
        $this->scanner($this->report(['/g/1']))->scanAndCompare();

        self::assertNull($this->store->fetchNotified());
    }

    public function test_a_sent_notification_advances_the_last_notified_report(): void
    {
        $scanner = $this->scanner($this->report(['/g/1']));
        $change = $scanner->scanAndCompare();

        $scanner->recordNotification($change, OrphanedResourceNotificationResult::Sent);

        self::assertSame($change->report, $this->store->fetchNotified());
    }

    public function test_finding_nothing_to_send_advances_the_last_notified_report(): void
    {
        $scanner = $this->scanner($this->report());
        $change = $scanner->scanAndCompare();

        $scanner->recordNotification($change, OrphanedResourceNotificationResult::Unchanged);

        self::assertSame($change->report, $this->store->fetchNotified());
    }

    public function test_a_failed_notification_leaves_the_last_notified_report_alone(): void
    {
        $notified = $this->report();
        $this->store->markNotified($notified);
        $scanner = $this->scanner($this->report(['/g/1']));

        $scanner->recordNotification($scanner->scanAndCompare(), OrphanedResourceNotificationResult::Failed);

        self::assertSame($notified, $this->store->fetchNotified());
    }

    public function test_no_recipients_leaves_the_last_notified_report_alone(): void
    {
        $scanner = $this->scanner($this->report(['/g/1']));

        $scanner->recordNotification($scanner->scanAndCompare(), OrphanedResourceNotificationResult::NoRecipients);

        self::assertNull($this->store->fetchNotified());
    }

    private function scanner(OrphanedResourceReport $report): OrphanedResourceScanner
    {
        $detector = $this->createStub(OrphanedResourceDetector::class);
        $detector->method('detect')->willReturn($report);

        return new OrphanedResourceScanner($detector, $this->store);
    }

    /**
     * @param list<string> $componentGroups
     */
    private function report(array $componentGroups = []): OrphanedResourceReport
    {
        return new OrphanedResourceReport(new \DateTimeImmutable(), $componentGroups);
    }
}
