<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\EventListener\Doctrine;

use Doctrine\ORM\Event\PostUpdateEventArgs;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\RefreshToken\Storage\RefreshTokenStorageInterface;
use Silverback\ApiComponentsBundle\Security\JWTManager;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * @author Daniel West <daniel@silverback.is>
 */
final readonly class UserSessionExpiryListener
{
    public function __construct(private RefreshTokenStorageInterface $storage, private ?TokenStorageInterface $tokenStorage = null)
    {
    }

    public function postUpdate(PostUpdateEventArgs $eventArgs): void
    {
        $user = $eventArgs->getObject();
        if (!$user instanceof AbstractUser) {
            return;
        }

        $changeSet = $eventArgs->getObjectManager()->getUnitOfWork()->getEntityChangeSet($user);
        if (isset($changeSet['enabled']) && !$user->isEnabled()) {
            $this->storage->expireAll($user);
        } elseif (isset($changeSet['password'])) {
            $this->storage->expireAll($user, $this->ownSessionId($user));
        }
    }

    private function ownSessionId(AbstractUser $user): ?string
    {
        $token = $this->tokenStorage?->getToken();
        $actor = $token?->getUser();
        $sessionId = $token?->hasAttribute(JWTManager::SESSION_CLAIM) ? $token->getAttribute(JWTManager::SESSION_CLAIM) : null;

        return $actor instanceof AbstractUser && null !== $user->getId() && $user->getId()->equals($actor->getId()) && \is_string($sessionId) ? $sessionId : null;
    }
}
