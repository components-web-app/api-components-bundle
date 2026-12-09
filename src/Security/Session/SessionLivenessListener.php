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

use Lexik\Bundle\JWTAuthenticationBundle\Event\JWTAuthenticatedEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Exception\InvalidTokenException;
use Silverback\ApiComponentsBundle\RefreshToken\Storage\RefreshTokenStorageInterface;
use Silverback\ApiComponentsBundle\Security\JWTManager;
use Symfony\Component\HttpFoundation\RequestStack;

final readonly class SessionLivenessListener
{
    public const string LOGOUT_ROUTE = 'api_components_logout';

    public function __construct(private RefreshTokenStorageInterface $storage, private ?RequestStack $requestStack = null)
    {
    }

    public function onJWTAuthenticated(JWTAuthenticatedEvent $event): void
    {
        if (self::LOGOUT_ROUTE === $this->requestStack?->getMainRequest()?->attributes->get('_route')) {
            return;
        }
        $sessionId = $event->getPayload()[JWTManager::SESSION_CLAIM] ?? null;
        $user = $event->getToken()->getUser();
        if (null === $user || !\is_string($sessionId) || !$this->storage->isLive($user, $sessionId)) {
            throw new InvalidTokenException('Invalid JWT Token');
        }
    }
}
