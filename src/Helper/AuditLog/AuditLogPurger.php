<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Helper\AuditLog;

use Doctrine\DBAL\Types\Types;
use Psr\Clock\ClockInterface;

final readonly class AuditLogPurger
{
    public function __construct(
        private AuditLogWriter $writer,
        private ClockInterface $clock,
        private mixed $maxAgeDays,
        private mixed $clientAddressMaxAgeDays,
    ) {
    }

    /**
     * @return array{expired: int, clientAddressesCleared: int}
     */
    public function purge(): array
    {
        $limits = new AuditLogLimits($this->maxAgeDays, $this->clientAddressMaxAgeDays);
        [$connection, $table, $columns] = $this->writer->table();
        $now = AuditLogWriter::utc($this->clock->now());

        $expired = (int) $connection->createQueryBuilder()
            ->delete($table)
            ->where($columns['createdAt'] . ' < :cutoff')
            ->setParameter('cutoff', $now->modify(\sprintf('-%d days', $limits->maxAgeDays)), Types::DATETIME_IMMUTABLE)
            ->executeStatement();

        $cleared = (int) $connection->createQueryBuilder()
            ->update($table)
            ->set($columns['clientAddress'], 'NULL')
            ->where($columns['createdAt'] . ' < :cutoff')
            ->andWhere($columns['clientAddress'] . ' IS NOT NULL')
            ->setParameter('cutoff', $now->modify(\sprintf('-%d days', $limits->clientAddressMaxAgeDays)), Types::DATETIME_IMMUTABLE)
            ->executeStatement();

        return ['expired' => $expired, 'clientAddressesCleared' => $cleared];
    }
}
