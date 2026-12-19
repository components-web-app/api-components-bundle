<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\ApiPlatform\Parameter;

use ApiPlatform\Doctrine\Orm\Filter\FilterInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\BackwardCompatibleFilterDescriptionTrait;
use ApiPlatform\Metadata\JsonSchemaFilterInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Parameter;
use Cwa\ApiBundle\Security\RoleLevel;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;

final class RoleLevelFilter implements FilterInterface, JsonSchemaFilterInterface
{
    use BackwardCompatibleFilterDescriptionTrait;

    public function __construct(private readonly RoleHierarchyInterface $roleHierarchy)
    {
    }

    public function apply(QueryBuilder $queryBuilder, QueryNameGeneratorInterface $queryNameGenerator, string $resourceClass, ?Operation $operation = null, array $context = []): void
    {
        $alias = $queryBuilder->getRootAliases()[0];
        $level = RoleLevel::from($context['parameter']->getValue());
        $isUser = RoleLevel::User === $level;

        $users = $queryBuilder->getEntityManager()->createQueryBuilder()
            ->select('account.id', 'account.roles')
            ->from($resourceClass, 'account')
            ->getQuery()
            ->toIterable([], Query::HYDRATE_ARRAY);
        $ids = [];
        foreach ($users as ['id' => $id, 'roles' => $roles]) {
            $levelOfUser = RoleLevel::ofReachedRoles($this->roleHierarchy->getReachableRoleNames($roles));
            if ($isUser ? $level !== $levelOfUser : $level === $levelOfUser) {
                $ids[] = (string) $id;
            }
        }

        if ($isUser && !$ids) {
            return;
        }

        $parameter = $queryNameGenerator->generateParameterName('userIds');
        $queryBuilder
            ->andWhere(\sprintf('%s.id %s (:%s)', $alias, $isUser ? 'NOT IN' : 'IN', $parameter))
            ->setParameter($parameter, $ids);
    }

    /**
     * @return array<string, mixed>
     */
    public function getSchema(Parameter $parameter): array
    {
        return ['type' => 'string', 'enum' => array_column(RoleLevel::cases(), 'value')];
    }
}
