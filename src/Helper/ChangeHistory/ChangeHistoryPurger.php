<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Helper\ChangeHistory;

use Psr\Clock\ClockInterface;
use Silverback\ApiComponentsBundle\Repository\ChangeHistory\ChangeHistoryEntryRepository;

final readonly class ChangeHistoryPurger
{
    public function __construct(
        private ChangeHistoryEntryRepository $repository,
        private ClockInterface $clock,
        private mixed $maxAgeDays,
        private mixed $maxEntries,
    ) {
    }

    /**
     * @return array{expired: int, overCap: int}
     */
    public function purge(): array
    {
        $limits = new ChangeHistoryLimits($this->maxAgeDays, $this->maxEntries);
        $kept = $this->latestPublishes();

        $expired = $this->repository->idsModifiedBefore($this->clock->now()->modify(\sprintf('-%d days', $limits->maxAgeDays)));
        $deletedExpired = $this->repository->delete(array_diff($expired, $kept));

        $over = $this->repository->countEntries() - $limits->maxEntries;
        $deletedOverCap = 0;
        if ($over > 0) {
            $oldest = $this->repository->oldestIds($over + \count($kept));
            $deletedOverCap = $this->repository->delete(\array_slice(array_values(array_diff($oldest, $kept)), 0, $over));
        }

        return ['expired' => $deletedExpired, 'overCap' => $deletedOverCap];
    }

    /**
     * @return list<string>
     */
    private function latestPublishes(): array
    {
        $kept = [];
        foreach ($this->repository->publishesNewestFirst() as [$id, $iri]) {
            $kept[$iri] ??= $id;
        }

        return array_values($kept);
    }
}
