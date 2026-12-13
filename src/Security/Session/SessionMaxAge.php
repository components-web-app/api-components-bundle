<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Security\Session;

use Silverback\ApiComponentsBundle\RefreshToken\Storage\LiveSession;

final readonly class SessionMaxAge
{
    public const int MIN_DAYS = 1;
    public const int MAX_DAYS = 365;
    public const int DEFAULT_DAYS = 7;
    public const string REASON = 'session_expired';

    public ?int $days;

    public function __construct(int|string|null $days = self::DEFAULT_DAYS)
    {
        $this->days = self::valid($days);
    }

    public function endsAt(LiveSession $session): ?\DateTimeImmutable
    {
        if (null === $this->days || null === $session->startedAt) {
            return null;
        }

        return $session->startedAt->modify(\sprintf('+%d days', $this->days));
    }

    public function isReached(LiveSession $session, \DateTimeInterface $now): bool
    {
        $endsAt = $this->endsAt($session);

        return null !== $endsAt && $now->getTimestamp() >= $endsAt->getTimestamp();
    }

    private static function valid(int|string|null $days): ?int
    {
        if (null === $days || '' === $days) {
            return null;
        }
        $value = filter_var($days, \FILTER_VALIDATE_INT, ['options' => ['min_range' => self::MIN_DAYS, 'max_range' => self::MAX_DAYS]]);
        if (false === $value) {
            throw new \InvalidArgumentException(\sprintf('silverback_api_components.user.session_max_age_days must be a whole number of days from %d to %d, or empty for no limit, got "%s".', self::MIN_DAYS, self::MAX_DAYS, $days));
        }

        return $value;
    }
}
