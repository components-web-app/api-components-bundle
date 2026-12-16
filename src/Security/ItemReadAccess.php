<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Security;

use ApiPlatform\Metadata\Operation;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractComponent;
use Silverback\ApiComponentsBundle\Entity\Core\RoutableInterface;
use Silverback\ApiComponentsBundle\Security\Voter\AbstractRoutableVoter;
use Silverback\ApiComponentsBundle\Security\Voter\ComponentVoter;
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

        if ($data instanceof RoutableInterface && !$this->authorizationChecker->isGranted(AbstractRoutableVoter::READ_ROUTABLE, $data)) {
            throw new AccessDeniedException('Page access denied.');
        }
    }
}
