<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Helper\TwoFactor;

use OTPHP\TOTP;
use ParagonIE\ConstantTime\Base32;
use Psr\Clock\ClockInterface;

final readonly class TotpAuthenticator
{
    public const int PERIOD = 30;
    public const int WINDOW = 1;

    private \Closure $equals;

    /**
     * @param (\Closure(string, string): bool)|null $equals
     */
    public function __construct(private ClockInterface $clock, ?\Closure $equals = null)
    {
        $this->equals = $equals ?? hash_equals(...);
    }

    public static function newSecret(): string
    {
        return Base32::encodeUpperUnpadded(random_bytes(20));
    }

    public static function provisioningUri(#[\SensitiveParameter] string $secret, string $label, string $issuer): string
    {
        $totp = TOTP::createFromSecret($secret);
        $totp->setLabel($label);
        $totp->setIssuer($issuer);

        return $totp->getProvisioningUri();
    }

    public static function codeAt(#[\SensitiveParameter] string $secret, int $timestamp): string
    {
        return TOTP::createFromSecret($secret)->at($timestamp);
    }

    public function currentStep(): int
    {
        return intdiv($this->clock->now()->getTimestamp(), self::PERIOD);
    }

    public function matchingStep(#[\SensitiveParameter] string $secret, #[\SensitiveParameter] string $code, ?int $lastStep): ?int
    {
        $current = $this->currentStep();
        $matched = null;
        for ($step = $current - self::WINDOW; $step <= $current + self::WINDOW; ++$step) {
            $isEqual = ($this->equals)(self::codeAt($secret, $step * self::PERIOD), $code);
            $isUnused = null === $lastStep || $step > $lastStep;
            $matched = $isEqual && $isUnused ? $step : $matched;
        }

        return $matched;
    }
}
