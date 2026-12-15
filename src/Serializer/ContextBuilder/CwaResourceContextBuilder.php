<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Serializer\ContextBuilder;

use ApiPlatform\State\SerializerContextBuilderInterface;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractComponent;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractPageData;
use Silverback\ApiComponentsBundle\Serializer\CwaGroups;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;

/**
 * @author Daniel West <daniel@silverback.is>
 */
final class CwaResourceContextBuilder implements SerializerContextBuilderInterface
{
    public function __construct(
        private SerializerContextBuilderInterface $decorated,
        private RoleHierarchyInterface $roleHierarchy,
        private Security $security,
    ) {
    }

    public function createFromRequest(Request $request, bool $normalization, ?array $extractedAttributes = null): array
    {
        $context = $this->decorated->createFromRequest($request, $normalization, $extractedAttributes);

        if (
            !is_a($resourceClass = $context['resource_class'], AbstractComponent::class, true)
            && !is_a($resourceClass, AbstractPageData::class, true)
        ) {
            return $context;
        }

        $user = $this->security->getUser();
        $context['groups'] = [...($context['groups'] ?? []), ...CwaGroups::for($resourceClass, $normalization, null === $user ? [] : $this->roleHierarchy->getReachableRoleNames($user->getRoles()))];

        return $context;
    }
}
