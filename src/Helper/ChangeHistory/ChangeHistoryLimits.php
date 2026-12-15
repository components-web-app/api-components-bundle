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

final readonly class ChangeHistoryLimits
{
    public const int MIN_AGE_DAYS = 1;
    public const int MAX_AGE_DAYS = 60;
    public const int DEFAULT_AGE_DAYS = 30;
    public const int MIN_ENTRIES = 100;
    public const int MAX_ENTRIES = 50000;
    public const int DEFAULT_ENTRIES = 10000;

    public int $maxAgeDays;
    public int $maxEntries;

    public function __construct(mixed $maxAgeDays, mixed $maxEntries)
    {
        $this->maxAgeDays = self::bounded('max_age_days', $maxAgeDays, self::MIN_AGE_DAYS, self::MAX_AGE_DAYS);
        $this->maxEntries = self::bounded('max_entries', $maxEntries, self::MIN_ENTRIES, self::MAX_ENTRIES);
    }

    private static function bounded(string $name, mixed $value, int $min, int $max): int
    {
        if (\is_string($value) && 1 === preg_match('/\A[0-9]+\z/', $value)) {
            $value = (int) $value;
        }
        if (!\is_int($value) || $value < $min || $value > $max) {
            throw new \InvalidArgumentException(\sprintf('silverback_api_components.change_history.%s must be an integer from %d to %d; got %s.', $name, $min, $max, \is_scalar($value) ? var_export($value, true) : get_debug_type($value)));
        }

        return $value;
    }
}
