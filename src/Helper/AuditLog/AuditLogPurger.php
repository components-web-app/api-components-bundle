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

use Psr\Clock\ClockInterface;
use Silverback\ApiComponentsBundle\Repository\AuditLog\AuditLogEntryRepository;

final readonly class AuditLogPurger
{
    public function __construct(
        private AuditLogEntryRepository $store,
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
        $now = AuditLogEntryRepository::utc($this->clock->now());
        $expired = $this->store->deleteCreatedBefore($now->modify(\sprintf('-%d days', $limits->maxAgeDays)));
        $cleared = $this->store->clearClientAddressesCreatedBefore($now->modify(\sprintf('-%d days', $limits->clientAddressMaxAgeDays)));

        return ['expired' => $expired, 'clientAddressesCleared' => $cleared];
    }
}
