<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Security\Session;

use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Security\AdminRoles;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;

final readonly class IdleTimeout
{
    public const int MIN_MINUTES = 5;
    public const int MAX_MINUTES = 1440;
    public const int DEFAULT_MINUTES = 30;
    public const array DEFAULT_ROLES = [AdminRoles::CMS_ADMIN, AdminRoles::USER_ADMIN];
    public const string REASON = 'idle_timeout';
    public const string REVOKED_REASON = 'session_revoked';

    private ?int $defaultMinutes;

    /**
     * @param list<string> $roles
     */
    public function __construct(
        private RoleHierarchyInterface $roleHierarchy,
        int|string|null $defaultMinutes = self::DEFAULT_MINUTES,
        private array $roles = self::DEFAULT_ROLES,
    ) {
        $this->defaultMinutes = null === $defaultMinutes || '' === $defaultMinutes ? null : (int) $defaultMinutes;
    }

    public function minutesFor(AbstractUser $user): ?int
    {
        return $user->getIdleTimeoutMinutes() ?? $this->defaultFor($user);
    }

    public function defaultFor(AbstractUser $user): ?int
    {
        if (null === $this->defaultMinutes) {
            return null;
        }

        return [] === array_intersect($this->roles, $this->roleHierarchy->getReachableRoleNames($user->getRoles())) ? null : $this->defaultMinutes;
    }

    public function isIdle(AbstractUser $user, int $expiredAt, int $now): bool
    {
        $minutes = $this->minutesFor($user);

        return null !== $minutes && $now - $expiredAt > $minutes * 60;
    }
}
