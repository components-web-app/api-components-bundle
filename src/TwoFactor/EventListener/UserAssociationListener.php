<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\TwoFactor\EventListener;

use Doctrine\ORM\Event\LoadClassMetadataEventArgs;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\TwoFactor\Entity\TwoFactorEntityInterface;

final readonly class UserAssociationListener
{
    /**
     * @param class-string<AbstractUser> $userClass
     */
    public function __construct(private string $userClass)
    {
    }

    public function loadClassMetadata(LoadClassMetadataEventArgs $eventArgs): void
    {
        $metadata = $eventArgs->getClassMetadata();
        if (is_a($metadata->getName(), TwoFactorEntityInterface::class, true) && $metadata->hasAssociation('user')) {
            $mapping = ['targetEntity' => $this->userClass] + $metadata->getAssociationMapping('user')->toArray();
            unset($metadata->associationMappings['user']);
            $metadata->mapManyToOne($mapping);
        }
    }
}
