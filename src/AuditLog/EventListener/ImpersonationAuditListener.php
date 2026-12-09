<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\AuditLog\EventListener;

use Silverback\ApiComponentsBundle\AuditLog\AuditLog;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Http\Event\SwitchUserEvent;

final readonly class ImpersonationAuditListener
{
    public function __construct(private AuditLog $auditLog, private TokenStorageInterface $tokenStorage)
    {
    }

    public function onSwitchUser(SwitchUserEvent $event): void
    {
        $token = $event->getToken();
        if ($token instanceof SwitchUserToken) {
            $this->auditLog->record(AuditLog::IMPERSONATION_STARTED, $event->getTargetUser(), actor: $token->getOriginalToken()->getUser());

            return;
        }
        $current = $this->tokenStorage->getToken();
        if ($current instanceof SwitchUserToken) {
            $this->auditLog->record(AuditLog::IMPERSONATION_ENDED, $current->getUser(), actor: $token?->getUser() ?? $current->getOriginalToken()->getUser());
        }
    }
}
