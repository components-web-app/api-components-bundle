<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Sso\EventListener;

use Doctrine\ORM\Event\PostUpdateEventArgs;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\RefreshToken\Storage\RefreshTokenStorageInterface;

final readonly class SsoOnlyListener
{
    public function __construct(private RefreshTokenStorageInterface $refreshTokens)
    {
    }

    public function postUpdate(PostUpdateEventArgs $eventArgs): void
    {
        $user = $eventArgs->getObject();
        if (!$user instanceof AbstractUser || !$user->isSsoOnly()) {
            return;
        }
        if (isset($eventArgs->getObjectManager()->getUnitOfWork()->getEntityChangeSet($user)['ssoOnly'])) {
            $this->refreshTokens->expireAll($user);
        }
    }
}
