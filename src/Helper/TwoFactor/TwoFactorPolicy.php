<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Helper\TwoFactor;

use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Security\AdminRoles;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;
use Symfony\Component\Security\Core\User\UserInterface;

final readonly class TwoFactorPolicy
{
    public const array DEFAULT_REQUIRED_ROLES = [AdminRoles::CMS_EDITOR, AdminRoles::USER_ADMIN];

    /**
     * @param list<string> $requiredRoles
     */
    public function __construct(
        private RoleHierarchyInterface $roleHierarchy,
        private array $requiredRoles,
        private bool $trustedDeviceEnabled,
        private int $trustedDeviceDays,
        private bool $trustedDeviceForRequiredRoles,
        private bool $enforceRequiredRoles,
        private ?TwoFactorSetupSkip $setupSkip = null,
    ) {
    }

    /**
     * @param array<string> $roles
     */
    public function isRequiredForRoles(array $roles): bool
    {
        return $this->enforceRequiredRoles && [] !== $this->requiredRoles && [] !== array_intersect($this->requiredRoles, $this->roleHierarchy->getReachableRoleNames($roles));
    }

    public function isRequired(UserInterface $user): bool
    {
        return $this->isRequiredForRoles($user->getRoles());
    }

    public function isRequiredNow(UserInterface $user): bool
    {
        return $user instanceof AbstractUser ? $this->isRequiredNowFor($user->getRoles(), $user->isTwoFactorEnabled(), $user->getTwoFactorSetupSkippedAt()) : $this->isRequired($user);
    }

    /**
     * @param array<string> $roles
     */
    public function isRequiredNowFor(array $roles, bool $twoFactorEnabled, ?\DateTimeImmutable $setupSkippedAt): bool
    {
        return $this->isRequiredForRoles($roles) && true !== $this->setupSkip?->isInForceFor($twoFactorEnabled, $setupSkippedAt);
    }

    public function canSkipSetup(AbstractUser $user): bool
    {
        return !$user->isTwoFactorEnabled() && $this->isRequired($user) && true === $this->setupSkip?->canSkip($user);
    }

    public function setupSkipDays(): ?int
    {
        return null === $this->setupSkip ? 0 : $this->setupSkip->days();
    }

    public function isSetupSkipDeadlineEnforced(): bool
    {
        return true === $this->setupSkip?->isDeadlineEnforced();
    }

    /**
     * @return array{until: string|null}|null
     */
    public function setupSkip(AbstractUser $user): ?array
    {
        return $this->setupSkip?->status($user);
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
