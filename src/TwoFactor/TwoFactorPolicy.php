<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\TwoFactor;

use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;
use Symfony\Component\Security\Core\User\UserInterface;

final readonly class TwoFactorPolicy
{
    /**
     * @param list<string> $requiredRoles
     */
    public function __construct(
        private RoleHierarchyInterface $roleHierarchy,
        private array $requiredRoles,
        private bool $trustedDeviceEnabled,
        private int $trustedDeviceDays,
        private bool $trustedDeviceForRequiredRoles,
    ) {
    }

    /**
     * @param array<string> $roles
     */
    public function isRequiredForRoles(array $roles): bool
    {
        return [] !== $this->requiredRoles && [] !== array_intersect($this->requiredRoles, $this->roleHierarchy->getReachableRoleNames($roles));
    }

    public function isRequired(UserInterface $user): bool
    {
        return $this->isRequiredForRoles($user->getRoles());
    }

    public function trustedDeviceLifetime(UserInterface $user): ?int
    {
        if (!$this->trustedDeviceEnabled || (!$this->trustedDeviceForRequiredRoles && $this->isRequired($user))) {
            return null;
        }

        return $this->trustedDeviceDays * 86400;
    }

    public function trustedDeviceDays(UserInterface $user): ?int
    {
        return null === $this->trustedDeviceLifetime($user) ? null : $this->trustedDeviceDays;
    }
}
