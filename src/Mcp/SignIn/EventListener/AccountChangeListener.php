<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Mcp\SignIn\EventListener;

use Doctrine\ORM\Event\PostUpdateEventArgs;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Connections;
use Symfony\Contracts\Service\ServiceProviderInterface;

final readonly class AccountChangeListener
{
    /**
     * @param ServiceProviderInterface<Connections> $services
     */
    public function __construct(private ServiceProviderInterface $services)
    {
    }

    public function postUpdate(PostUpdateEventArgs $eventArgs): void
    {
        $user = $eventArgs->getObject();
        if (!$user instanceof AbstractUser) {
            return;
        }
        $changeSet = $eventArgs->getObjectManager()->getUnitOfWork()->getEntityChangeSet($user);
        $reason = match (true) {
            isset($changeSet['enabled']) && !$user->isEnabled() => Connections::REASON_ACCOUNT_DISABLED,
            isset($changeSet['password']) => Connections::REASON_PASSWORD_CHANGED,
            isset($changeSet['twoFactorEnabled']) => Connections::REASON_TWO_FACTOR_CHANGED,
            default => null,
        };
        if (null !== $reason) {
            $this->services->get('connections')->disconnectAll($user, $reason);
        }
    }
}
