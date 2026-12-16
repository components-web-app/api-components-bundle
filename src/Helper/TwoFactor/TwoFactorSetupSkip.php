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

use Doctrine\Persistence\ManagerRegistry;
use Psr\Clock\ClockInterface;
use Silverback\ApiComponentsBundle\Entity\Core\SiteConfigParameter;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Symfony\Contracts\Service\ResetInterface;

final class TwoFactorSetupSkip implements ResetInterface
{
    public const string SITE_CONFIG_KEY = 'twoFactorSetupSkipDays';
    public const string SITE_CONFIG_NEVER = 'never';
    public const int MAX_SITE_CONFIG_DAYS = 365;
    public const int DEFAULT_DAYS = 30;

    private ?int $configuredDays;
    private bool $isRead = false;
    private int|string|null $setting = null;

    public function __construct(
        private readonly ManagerRegistry $registry,
        private readonly ClockInterface $clock,
        int|string|null $configuredDays = self::DEFAULT_DAYS,
        private readonly bool $deadlineEnforced = false,
    ) {
        $this->configuredDays = self::validDays($configuredDays);
    }

    public static function parse(mixed $value): int|string|null
    {
        if (self::SITE_CONFIG_NEVER === $value) {
            return self::SITE_CONFIG_NEVER;
        }
        if (!\is_string($value) || 1 !== preg_match('/\A[0-9]{1,3}\z/', $value)) {
            return null;
        }
        $days = (int) $value;

        return $days <= self::MAX_SITE_CONFIG_DAYS ? $days : null;
    }

    public function days(): ?int
    {
        $setting = $this->setting();

        return match (true) {
            self::SITE_CONFIG_NEVER === $setting => null,
            \is_int($setting) => $setting,
            default => $this->configuredDays,
        };
    }

    public function isAllowed(): bool
    {
        return 0 !== $this->days();
    }

    public function isDeadlineEnforced(): bool
    {
        return $this->deadlineEnforced;
    }

    public function canSkip(AbstractUser $user): bool
    {
        if (!$this->isAllowed()) {
            return false;
        }

        return !$this->deadlineEnforced || null === $user->getTwoFactorSetupSkippedAt() || $this->isInForce($user);
    }

    /**
     * @return array{until: string|null}|null
     */
    public function status(AbstractUser $user): ?array
    {
        return $this->statusFor($user->isTwoFactorEnabled(), $user->getTwoFactorSetupSkippedAt());
    }

    public function isInForceFor(bool $twoFactorEnabled, ?\DateTimeImmutable $skippedAt): bool
    {
        return null !== $this->statusFor($twoFactorEnabled, $skippedAt);
    }

    /**
     * @return array{until: string|null}|null
     */
    private function statusFor(bool $twoFactorEnabled, ?\DateTimeImmutable $skippedAt): ?array
    {
        if (null === $skippedAt || $twoFactorEnabled) {
            return null;
        }
        $days = $this->days();
        if (null === $days) {
            return ['until' => null];
        }
        $until = $skippedAt->modify(\sprintf('+%d days', $days));

        return $until > $this->clock->now() ? ['until' => $until->format(\DATE_ATOM)] : null;
    }

    public function isInForce(AbstractUser $user): bool
    {
        return null !== $this->status($user);
    }

    public function reset(): void
    {
        $this->isRead = false;
        $this->setting = null;
    }

    private function setting(): int|string|null
    {
        if (!$this->isRead) {
            $parameter = $this->registry->getManagerForClass(SiteConfigParameter::class)?->find(SiteConfigParameter::class, self::SITE_CONFIG_KEY);
            $this->setting = self::parse($parameter instanceof SiteConfigParameter ? $parameter->getValue() : null);
            $this->isRead = true;
        }

        return $this->setting;
    }

    private static function validDays(int|string|null $days): ?int
    {
        if (null === $days || '' === $days) {
            return null;
        }
        $value = \is_int($days) ? $days : (1 === preg_match('/\A[0-9]+\z/', $days) ? (int) $days : null);
        if (null === $value || $value < 0) {
            throw new \InvalidArgumentException(\sprintf('silverback_api_components.two_factor.setup_skip_days must be a whole number of days from 0, or empty for a skip that never ends, got "%s".', $days));
        }

        return $value;
    }
}
