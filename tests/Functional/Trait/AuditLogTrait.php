<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Functional\Trait;

use Silverback\ApiComponentsBundle\Repository\AuditLog\AuditLogEntryRepository;

trait AuditLogTrait
{
    /**
     * @return list<array<string, mixed>>
     */
    protected static function auditRows(?string $event = null): array
    {
        [$connection, $table, $columns] = static::getContainer()->get('silverback.api_components.repository.audit_log_entry')->table();
        $query = $connection->createQueryBuilder()->select('*')->from($table)->orderBy($columns['sequence'], 'ASC');
        if (null !== $event) {
            $query->where($columns['event'] . ' = :event')->setParameter('event', $event);
        }

        return $query->executeQuery()->fetchAllAssociative();
    }

    /**
     * @return list<string>
     */
    protected static function auditEvents(): array
    {
        return array_map(static fn (array $row): string => (string) $row['event'], static::auditRows());
    }

    /**
     * @return array<string, mixed>
     */
    protected static function assertOneAuditRow(string $event): array
    {
        $rows = static::auditRows($event);
        static::assertCount(1, $rows, \sprintf('Expected one "%s" audit entry; the log holds %s.', $event, json_encode(static::auditEvents())));

        return $rows[0];
    }

    protected static function deleteAuditRows(): void
    {
        $store = static::getContainer()->get('silverback.api_components.repository.audit_log_entry');
        \assert($store instanceof AuditLogEntryRepository);
        [$connection, $table] = $store->table();
        $connection->executeStatement('DELETE FROM ' . $table);
    }
}
