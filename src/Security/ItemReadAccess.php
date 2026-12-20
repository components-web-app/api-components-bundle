<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Security;

use ApiPlatform\Metadata\Operation;
use Cwa\ApiBundle\Entity\Core\AbstractComponent;
use Cwa\ApiBundle\Entity\Core\ComponentPosition;
use Cwa\ApiBundle\Entity\Core\RoutableInterface;
use Cwa\ApiBundle\Security\Voter\AbstractRoutableVoter;
use Cwa\ApiBundle\Security\Voter\ComponentPositionVoter;
use Cwa\ApiBundle\Security\Voter\ComponentVoter;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * @author Daniel West <daniel@silverback.is>
 */
final readonly class ItemReadAccess
{
    public const string OPT_OUT_EXTRA_PROPERTY = 'item_read_security';

    public function __construct(private AuthorizationCheckerInterface $authorizationChecker)
    {
    }

    public function denyUnlessGranted(Operation $operation, mixed $data): void
    {
        if (false === ($operation->getExtraProperties()[self::OPT_OUT_EXTRA_PROPERTY] ?? true)) {
            return;
        }

        if ($data instanceof AbstractComponent && !$this->authorizationChecker->isGranted(ComponentVoter::READ_COMPONENT, $data)) {
            throw new AccessDeniedException('Component access denied.');
        }

        if ($data instanceof ComponentPosition && !$this->authorizationChecker->isGranted(ComponentPositionVoter::READ_POSITION, $data)) {
            throw new AccessDeniedException('Component position access denied.');
        }

        if ($data instanceof RoutableInterface && !$this->authorizationChecker->isGranted(AbstractRoutableVoter::READ_ROUTABLE, $data)) {
            throw new AccessDeniedException('Page access denied.');
        }
    }
}
