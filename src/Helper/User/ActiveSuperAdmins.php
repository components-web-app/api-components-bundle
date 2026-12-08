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

use Doctrine\ORM\EntityManagerInterface;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Repository\User\UserRepositoryInterface;
use Silverback\ApiComponentsBundle\Security\AdminRoles;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;

/**
 * @author Daniel West <daniel@silverback.is>
 */
final readonly class ActiveSuperAdmins
{
    public function __construct(
        private UserRepositoryInterface $userRepository,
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

    public function lockAndCheckIsLast(AbstractUser $user): bool
    {
        $candidates = $this->activeIds($this->userRepository->findEnabledAccountStates());

        return [(string) $user->getId()] === $this->activeIds($this->userRepository->lockAccountStates($candidates));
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
