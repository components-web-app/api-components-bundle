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

use Lexik\Bundle\JWTAuthenticationBundle\Event\JWTAuthenticatedEvent;
use Silverback\ApiComponentsBundle\Exception\SessionEndedException;
use Silverback\ApiComponentsBundle\Helper\Session\CurrentSessionEnd;
use Silverback\ApiComponentsBundle\Helper\Session\IdleSessionGuard;
use Silverback\ApiComponentsBundle\Realtime\ApiResource\RealtimeEvent;
use Silverback\ApiComponentsBundle\RefreshToken\Storage\RefreshTokenStorageInterface;
use Silverback\ApiComponentsBundle\Security\JWTManager;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final readonly class SessionLivenessListener
{
    public const string LOGOUT_ROUTE = 'api_components_logout';
    public const string BACKGROUND_HEADER = 'X-CWA-Background';
    public const array BACKGROUND_ROUTES = [RealtimeEvent::OPERATION_NAME];

    public function __construct(
        private RefreshTokenStorageInterface $storage,
        private ?RequestStack $requestStack = null,
        private ?IdleSessionGuard $idleSessionGuard = null,
        private ?CurrentSessionEnd $currentSessionEnd = null,
    ) {
    }

    public function onJWTAuthenticated(JWTAuthenticatedEvent $event): void
    {
        $request = $this->requestStack?->getMainRequest();
        if (self::LOGOUT_ROUTE === $request?->attributes->get('_route')) {
            return;
        }
        $sessionId = $event->getPayload()[JWTManager::SESSION_CLAIM] ?? null;
        $user = $event->getToken()->getUser();
        $session = null === $user || !\is_string($sessionId) ? null : $this->storage->findLive($user, $sessionId);
        if (null === $session) {
            throw SessionEndedException::revoked()->asInvalidToken();
        }
        if (true === $this->idleSessionGuard?->endIfTooOld($user, $sessionId, $session)) {
            throw SessionEndedException::tooOld()->asInvalidToken();
        }
        if (true === $this->idleSessionGuard?->endIfIdle($user, $sessionId, $session)) {
            throw SessionEndedException::idle()->asInvalidToken();
        }
        $this->currentSessionEnd?->remember($sessionId, $session);
        if (null === $request || null === $this->idleSessionGuard || self::isBackground($request)) {
            return;
        }
        $now = $this->idleSessionGuard->now();
        if ($session->isActivityDue($now)) {
            $this->storage->recordActivity($user, $sessionId, $now);
        }
    }

    public static function isBackground(Request $request): bool
    {
        return '1' === $request->headers->get(self::BACKGROUND_HEADER) || \in_array($request->attributes->get('_route'), self::BACKGROUND_ROUTES, true);
    }
}
