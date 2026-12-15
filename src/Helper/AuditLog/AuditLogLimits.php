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

final readonly class AuditLogLimits
{
    public const int MIN_AGE_DAYS = 1;
    public const int MAX_AGE_DAYS = 3650;
    public const int DEFAULT_AGE_DAYS = 365;
    public const int DEFAULT_CLIENT_ADDRESS_AGE_DAYS = 90;

    public int $maxAgeDays;
    public int $clientAddressMaxAgeDays;

    public function __construct(mixed $maxAgeDays, mixed $clientAddressMaxAgeDays)
    {
        $this->maxAgeDays = self::bounded('max_age_days', $maxAgeDays);
        $this->clientAddressMaxAgeDays = self::bounded('client_address_max_age_days', $clientAddressMaxAgeDays);
    }

    private static function bounded(string $name, mixed $value): int
    {
        if (\is_string($value) && 1 === preg_match('/\A[0-9]+\z/', $value)) {
            $value = (int) $value;
        }
        if (!\is_int($value) || $value < self::MIN_AGE_DAYS || $value > self::MAX_AGE_DAYS) {
            throw new \InvalidArgumentException(\sprintf('silverback_api_components.audit_log.%s must be an integer from %d to %d; got %s.', $name, self::MIN_AGE_DAYS, self::MAX_AGE_DAYS, \is_scalar($value) ? var_export($value, true) : get_debug_type($value)));
        }

        return $value;
    }
}
