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

use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Helper\HealthCheck\Content\ContentOrphanNotificationResult;

class ContentOrphanNotificationResultTest extends TestCase
{
    public function test_a_sent_notification_advances_the_baseline(): void
    {
        self::assertTrue(ContentOrphanNotificationResult::Sent->advancesBaseline());
    }

    public function test_finding_nothing_to_send_advances_the_baseline(): void
    {
        self::assertTrue(ContentOrphanNotificationResult::Unchanged->advancesBaseline());
    }

    public function test_a_failed_notification_does_not_advance_the_baseline(): void
    {
        self::assertFalse(ContentOrphanNotificationResult::Failed->advancesBaseline());
    }

    public function test_no_recipients_does_not_advance_the_baseline(): void
    {
        self::assertFalse(ContentOrphanNotificationResult::NoRecipients->advancesBaseline());
    }
}
