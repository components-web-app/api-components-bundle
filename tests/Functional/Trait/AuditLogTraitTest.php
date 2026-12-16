<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Functional\Trait;

use Cwa\ApiBundle\Helper\AuditLog\AuditLog;
use Cwa\ApiBundle\Helper\AuditLog\AuditLogRecord;
use Cwa\ApiBundle\Tests\Functional\FunctionalTestCase;

final class AuditLogTraitTest extends FunctionalTestCase
{
    use AuditLogTrait;

    public function test_rows_are_read_in_order_filtered_by_event_and_deleted(): void
    {
        static::bootKernel();
        self::deleteAuditRows();
        $writer = static::getContainer()->get('silverback.api_components.audit_log.writer');
        $writer->write(new AuditLogRecord(AuditLog::SIGN_IN));
        $writer->write(new AuditLogRecord(AuditLog::SIGN_OUT));

        self::assertSame(['sign_in', 'sign_out'], self::auditEvents());
        self::assertSame('sign_out', self::assertOneAuditRow(AuditLog::SIGN_OUT)['event']);
        self::deleteAuditRows();
        self::assertSame([], self::auditRows());
    }
}
