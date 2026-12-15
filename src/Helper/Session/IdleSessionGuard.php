<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Helper\Session;

use Psr\Clock\ClockInterface;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLog;
use Silverback\ApiComponentsBundle\RefreshToken\Storage\LiveSession;
use Silverback\ApiComponentsBundle\RefreshToken\Storage\RefreshTokenStorageInterface;
use Symfony\Component\Security\Core\User\UserInterface;

final readonly class IdleSessionGuard
{
    public function __construct(
        private RefreshTokenStorageInterface $storage,
        private IdleTimeout $idleTimeout,
        private ClockInterface $clock,
        private ?AuditLog $auditLog = null,
        private ?SessionMaxAge $maxAge = null,
    ) {
    }

    public function endsAt(LiveSession $session): ?\DateTimeImmutable
    {
        return $this->maxAge?->endsAt($session);
    }

    public function endIfTooOld(UserInterface $user, string $sessionId, LiveSession $session): bool
    {
        if (true !== $this->maxAge?->isReached($session, $this->clock->now())) {
            return false;
        }
        $this->end($user, $sessionId, SessionMaxAge::REASON);

        return true;
    }

    public function now(): \DateTimeImmutable
    {
        return $this->clock->now();
    }

    public function endIfIdle(UserInterface $user, string $sessionId, LiveSession $session): bool
    {
        if (!$this->idleTimeout->isIdle($user, $session, $this->clock->now())) {
            return false;
        }
        $this->end($user, $sessionId, IdleTimeout::REASON);

        return true;
    }

    private function end(UserInterface $user, string $sessionId, string $reason): void
    {
        $this->storage->expire($user, $sessionId);
        $this->auditLog?->record(AuditLog::SESSION_REFRESH, $user, AuditLog::FAILURE, $reason);
    }
}
