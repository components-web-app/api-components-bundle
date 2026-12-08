<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Helper\User;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Security\AdminRoles;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;

/**
 * @author Daniel West <daniel@silverback.is>
 */
final readonly class ActiveSuperAdmins
{
    public function __construct(
        private RoleHierarchyInterface $roleHierarchy,
        private bool $denyUnverifiedLogin = false,
    ) {
    }

    /**
     * @param array<string> $roles
     */
    public function isSuperAdmin(array $roles): bool
    {
        return \in_array(AdminRoles::SUPER_ADMIN, $this->roleHierarchy->getReachableRoleNames($roles), true);
    }

    public function includedWhenLoaded(AbstractUser $user, EntityManagerInterface $entityManager): bool
    {
        $original = $entityManager->getUnitOfWork()->getOriginalEntityData($user);

        return [] !== $original && $this->isActive($original);
    }

    public function lockAndCheckIsLast(AbstractUser $user, EntityManagerInterface $entityManager): bool
    {
        $candidates = $this->activeIds($this->createQueryBuilder($user, $entityManager)
            ->where('u.enabled = :enabled')
            ->setParameter('enabled', true)
            ->getQuery()
            ->toIterable([], Query::HYDRATE_ARRAY));

        $locked = $this->createQueryBuilder($user, $entityManager)
            ->where('u.id IN (:ids)')
            ->setParameter('ids', $candidates, ArrayParameterType::STRING)
            ->orderBy('u.id')
            ->getQuery()
            ->setHint(Query::HINT_FORCE_PARTIAL_LOAD, true)
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getArrayResult();

        return [(string) $user->getId()] === $this->activeIds($locked);
    }

    private function createQueryBuilder(AbstractUser $user, EntityManagerInterface $entityManager): QueryBuilder
    {
        return $entityManager->createQueryBuilder()
            ->select('u.id', 'u.roles', 'u.enabled', 'u.emailAddressVerified')
            ->from($entityManager->getClassMetadata($user::class)->rootEntityName, 'u');
    }

    /**
     * @param iterable<array<string, mixed>> $rows
     *
     * @return list<string>
     */
    private function activeIds(iterable $rows): array
    {
        $ids = [];
        foreach ($rows as $row) {
            if ($this->isActive($row)) {
                $ids[] = (string) $row['id'];
            }
        }

        return $ids;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function isActive(array $data): bool
    {
        return $data['enabled']
            && ($data['emailAddressVerified'] || !$this->denyUnverifiedLogin)
            && $this->isSuperAdmin($data['roles']);
    }
}
