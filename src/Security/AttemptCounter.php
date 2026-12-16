<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Security;

use Psr\Clock\ClockInterface;
use Silverback\ApiComponentsBundle\Repository\Security\AttemptCountRepository;

final readonly class AttemptCounter
{
    public const int KEEP_SECONDS = 86400;

    public function __construct(
        private AttemptCountRepository $store,
        private ClockInterface $clock,
    ) {
    }

    public function consume(string $key, int $limit, int $windowSeconds): AttemptLimit
    {
        if ($limit < 1 || $windowSeconds < 1 || $windowSeconds > self::KEEP_SECONDS) {
            throw new \InvalidArgumentException(\sprintf('An attempt limit needs a limit of at least 1 and a window of 1 to %d seconds.', self::KEEP_SECONDS));
        }
        $this->assertNoTransaction();
        $now = $this->now();
        $expired = $now->modify(\sprintf('-%d seconds', $windowSeconds));

        while (true) {
            if ($this->store->increment($key, $limit, $now, $expired)) {
                return $this->accepted($key, $limit, $now);
            }
            $row = $this->store->findWindow($key);
            if (null === $row) {
                if ($this->store->insertFirst($key, $now)) {
                    $this->store->deleteWindowsStartedBefore($now->modify(\sprintf('-%d seconds', self::KEEP_SECONDS)));

                    return $this->accepted($key, $limit, $now);
                }
            } elseif ($row['count'] >= $limit && $row['windowStart'] > $expired) {
                return new AttemptLimit(false, 0, $row['windowStart'], $row['windowStart']->modify(\sprintf('+%d seconds', $windowSeconds)));
            }
        }
    }

    public function refund(string $key, \DateTimeImmutable $windowStart): void
    {
        $this->assertNoTransaction();
        $this->store->refund($key, $windowStart);
    }

    private function accepted(string $key, int $limit, \DateTimeImmutable $now): AttemptLimit
    {
        $row = $this->store->findWindow($key) ?? throw new \LogicException('The attempt counter row is missing.');

        return new AttemptLimit(true, max(0, $limit - $row['count']), $row['windowStart'], $now);
    }

    private function assertNoTransaction(): void
    {
        if ($this->store->isInTransaction()) {
            throw new \LogicException('The attempt counter must not run inside a transaction, which could roll the attempt back.');
        }
    }

    private function now(): \DateTimeImmutable
    {
        $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));

        return $now->setTime((int) $now->format('H'), (int) $now->format('i'), (int) $now->format('s'));
    }
}
