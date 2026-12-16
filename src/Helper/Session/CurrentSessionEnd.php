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

use Silverback\ApiComponentsBundle\RefreshToken\Storage\LiveSession;
use Silverback\ApiComponentsBundle\RefreshToken\Storage\RefreshTokenStorageInterface;
use Silverback\ApiComponentsBundle\Security\JWTManager;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Contracts\Service\ResetInterface;

final class CurrentSessionEnd implements ResetInterface
{
    /** @var array<string, LiveSession> */
    private array $sessions = [];

    public function __construct(
        private readonly TokenStorageInterface $tokenStorage,
        private readonly RefreshTokenStorageInterface $storage,
        private readonly SessionMaxAge $maxAge,
    ) {
    }

    public function remember(string $sessionId, LiveSession $session): void
    {
        $this->sessions[$sessionId] = $session;
    }

    public function remembered(string $sessionId): ?LiveSession
    {
        return $this->sessions[$sessionId] ?? null;
    }

    public function endsAt(): ?\DateTimeImmutable
    {
        if (null === $this->maxAge->days) {
            return null;
        }
        $token = $this->tokenStorage->getToken();
        $sessionId = $token?->hasAttribute(JWTManager::SESSION_CLAIM) ? $token->getAttribute(JWTManager::SESSION_CLAIM) : null;
        $user = $token?->getUser();
        if (!\is_string($sessionId) || null === $user) {
            return null;
        }
        $session = $this->sessions[$sessionId] ?? $this->storage->findLive($user, $sessionId);
        if (null === $session) {
            return null;
        }
        $this->sessions[$sessionId] = $session;

        return $this->maxAge->endsAt($session)?->setTimezone(new \DateTimeZone('UTC'));
    }

    public function reset(): void
    {
        $this->sessions = [];
    }
}
