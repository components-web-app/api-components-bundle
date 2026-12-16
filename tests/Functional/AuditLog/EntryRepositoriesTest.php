<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Functional\AuditLog;

use Silverback\ApiComponentsBundle\ChangeHistory\Entity\ChangeHistoryEntry;
use Silverback\ApiComponentsBundle\Entity\AuditLog\AuditLogEntry;
use Silverback\ApiComponentsBundle\Repository\AuditLog\AuditLogEntryRepository;
use Silverback\ApiComponentsBundle\Repository\ChangeHistory\ChangeHistoryEntryRepository;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;

final class EntryRepositoriesTest extends FunctionalTestCase
{
    public function test_doctrine_gives_the_audit_log_and_change_history_entries_their_bundle_repositories(): void
    {
        static::bootKernel();
        $container = static::getContainer();
        $entityManager = static::getEntityManager();

        self::assertSame($container->get('silverback.api_components.repository.audit_log_entry'), $entityManager->getRepository(AuditLogEntry::class));
        self::assertInstanceOf(AuditLogEntryRepository::class, $entityManager->getRepository(AuditLogEntry::class));
        self::assertSame($container->get('silverback.api_components.repository.change_history_entry'), $entityManager->getRepository(ChangeHistoryEntry::class));
        self::assertInstanceOf(ChangeHistoryEntryRepository::class, $entityManager->getRepository(ChangeHistoryEntry::class));
    }
}
