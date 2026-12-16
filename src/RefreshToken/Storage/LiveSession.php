<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\RefreshToken\Storage;

final readonly class LiveSession
{
    public const int ACTIVITY_PRECISION_SECONDS = 60;

    /**
     * @param list<string>|null $roles
     */
    public function __construct(
        public ?\DateTimeImmutable $lastActivityAt = null,
        public ?array $roles = null,
        public ?int $idleTimeoutMinutes = null,
        public ?\DateTimeImmutable $startedAt = null,
        public ?LiveSessionUser $user = null,
    ) {
    }

    public function secondsSinceActivity(\DateTimeInterface $now): ?int
    {
        return null === $this->lastActivityAt ? null : $now->getTimestamp() - $this->lastActivityAt->getTimestamp();
    }

    public function isActivityDue(\DateTimeInterface $now): bool
    {
        $seconds = $this->secondsSinceActivity($now);

        return null === $seconds || $seconds >= self::ACTIVITY_PRECISION_SECONDS;
    }
}
