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
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Security\AdminRoles;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

final class UserContextBuilder implements SerializerContextBuilderInterface
{
    private SerializerContextBuilderInterface $decorated;
    private AuthorizationCheckerInterface $authorizationChecker;

    public function __construct(SerializerContextBuilderInterface $decorated, AuthorizationCheckerInterface $authorizationChecker)
    {
        $this->decorated = $decorated;
        $this->authorizationChecker = $authorizationChecker;
    }

    public function createFromRequest(Request $request, bool $normalization, ?array $extractedAttributes = null): array
    {
        $context = $this->decorated->createFromRequest($request, $normalization, $extractedAttributes);
        $resourceClass = $context['resource_class'] ?? null;

        if (!is_subclass_of($resourceClass, AbstractUser::class, true)) {
            return $context;
        }

        $serializerGroupsConfigured = isset($context['groups']) && \is_array($context['groups']);
        if (!$serializerGroupsConfigured) {
            $context['groups'] = [];
        }
        $postfix = false === $normalization ? 'input' : 'output';
        $context['groups'][] = \sprintf('User:%s', $postfix);

        if ($this->authorizationChecker->isGranted(AdminRoles::USER_ADMIN)) {
            $context['groups'][] = 'User:superAdmin';
        }

        return $context;
    }
}
