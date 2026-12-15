<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Security\EventListener;

use Doctrine\DBAL\Exception as DBALException;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLog;
use Silverback\ApiComponentsBundle\Security\AttemptCounter;
use Silverback\ApiComponentsBundle\Security\JWTManager;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Event\SwitchUserEvent;

final readonly class ImpersonationAuditListener
{
    public const string KEY_PREFIX = 'audit_log_impersonation:';

    public function __construct(
        private AuditLog $auditLog,
        private TokenStorageInterface $tokenStorage,
        private AttemptCounter $counter,
        private int|string $windowMinutes = 15,
    ) {
    }

    public function onSwitchUser(SwitchUserEvent $event): void
    {
        $token = $event->getToken();
        if ($token instanceof SwitchUserToken) {
            $original = $token->getOriginalToken();
            if ($this->isFirstInSession($original, $event->getTargetUser())) {
                $this->auditLog->record(AuditLog::IMPERSONATION_STARTED, $event->getTargetUser(), actor: $original->getUser());
            }

            return;
        }
        $current = $this->tokenStorage->getToken();
        if ($current instanceof SwitchUserToken) {
            $this->auditLog->record(AuditLog::IMPERSONATION_ENDED, $current->getUser(), actor: $token?->getUser() ?? $current->getOriginalToken()->getUser());
        }
    }

    private function isFirstInSession(TokenInterface $original, UserInterface $target): bool
    {
        $sessionId = $original->hasAttribute(JWTManager::SESSION_CLAIM) ? $original->getAttribute(JWTManager::SESSION_CLAIM) : null;
        $inSession = \is_string($sessionId) && '' !== $sessionId;
        $key = self::KEY_PREFIX . $original->getUserIdentifier() . "\0" . $target->getUserIdentifier() . "\0" . ($inSession ? 'sid:' . $sessionId : 'window');
        $window = $inSession ? AttemptCounter::KEEP_SECONDS : min(max(1, (int) $this->windowMinutes) * 60, AttemptCounter::KEEP_SECONDS);
        try {
            return $this->counter->consume($key, 1, $window)->isAccepted();
        } catch (DBALException|\LogicException) {
            return true;
        }
    }
}
