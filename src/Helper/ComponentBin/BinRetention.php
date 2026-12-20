<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Helper\ComponentBin;

final readonly class BinRetention
{
    public const int MIN_AGE_DAYS = 1;
    public const int MAX_AGE_DAYS = 3650;
    public const int DEFAULT_AGE_DAYS = 30;

    public function __construct(private mixed $maxAgeDays)
    {
    }

    public function removedAt(\DateTimeImmutable $deletedAt): \DateTimeImmutable
    {
        return $deletedAt->modify(\sprintf('+%d days', $this->days()));
    }

    public function cutoff(\DateTimeImmutable $now): \DateTimeImmutable
    {
        return $now->setTimezone(new \DateTimeZone('UTC'))->modify(\sprintf('-%d days', $this->days()));
    }

    private function days(): int
    {
        $days = $this->maxAgeDays;
        if (\is_string($days) && 1 === preg_match('/\A[0-9]+\z/', $days)) {
            $days = (int) $days;
        }
        if (!\is_int($days) || $days < self::MIN_AGE_DAYS || $days > self::MAX_AGE_DAYS) {
            throw new \InvalidArgumentException(\sprintf('cwa_api.bin.max_age_days must be an integer from %d to %d; got %s.', self::MIN_AGE_DAYS, self::MAX_AGE_DAYS, \is_scalar($days) ? var_export($days, true) : get_debug_type($days)));
        }

        return $days;
    }
}
