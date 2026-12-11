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
use Silverback\ApiComponentsBundle\RefreshToken\Storage\LiveSession;
use Silverback\ApiComponentsBundle\Security\AdminRoles;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;
use Symfony\Component\Security\Core\User\UserInterface;

final readonly class IdleTimeout
{
    public const int MIN_MINUTES = 5;
    public const int MAX_MINUTES = 1440;
    public const int DEFAULT_MINUTES = 30;
    public const array DEFAULT_ROLES = [AdminRoles::CMS_EDITOR, AdminRoles::CMS_ADMIN, AdminRoles::USER_ADMIN];
    public const string REASON = 'idle_timeout';
    public const string REVOKED_REASON = 'session_revoked';
    public const string SITE_CONFIG_KEY = 'idleTimeoutMinutes';
    public const string SITE_CONFIG_OFF = 'off';
    public const string SITE_CONFIG_ROLES_KEY = 'idleTimeoutRoles';
    public const array SITE_CONFIG_ROLES = ['ROLE_USER', AdminRoles::CMS_EDITOR, AdminRoles::CMS_ADMIN, AdminRoles::USER_ADMIN, 'ROLE_ADMIN', AdminRoles::SUPER_ADMIN];

    private ?int $defaultMinutes;

    /**
     * @param list<string> $roles
     */
    public function __construct(
        private RoleHierarchyInterface $roleHierarchy,
        int|string|null $defaultMinutes = self::DEFAULT_MINUTES,
        private array $roles = self::DEFAULT_ROLES,
        private ?IdleTimeoutSiteSetting $siteSetting = null,
    ) {
        $this->defaultMinutes = self::validDefault($defaultMinutes);
    }

    public function minutesFor(AbstractUser $user): ?int
    {
        return $this->limit($user->getIdleTimeoutMinutes(), $user->getRoles());
    }

    /**
     * @param array<string> $roles
     */
    public function limit(?int $ownMinutes, array $roles): ?int
    {
        return $ownMinutes ?? $this->defaultForRoles($roles);
    }

    public function defaultFor(AbstractUser $user): ?int
    {
        return $this->defaultForRoles($user->getRoles());
    }

    /**
     * @param array<string> $roles
     */
    public function defaultForRoles(array $roles): ?int
    {
        $reached = $this->roleHierarchy->getReachableRoleNames(array_values($roles));
        if ([] === array_intersect([...$this->roles, ...self::SITE_CONFIG_ROLES], $reached) || [] === array_intersect($this->siteSetting?->roles() ?? $this->roles, $reached)) {
            return null;
        }
        $setting = $this->siteSetting?->setting();

        return match (true) {
            self::SITE_CONFIG_OFF === $setting => null,
            \is_int($setting) => $setting,
            default => $this->defaultMinutes,
        };
    }

    public function isIdle(UserInterface $user, LiveSession $session, \DateTimeInterface $now): bool
    {
        $minutes = match (true) {
            null !== $session->roles => $this->limit($session->idleTimeoutMinutes, $session->roles),
            $user instanceof AbstractUser => $this->minutesFor($user),
            default => null,
        };
        $seconds = $session->secondsSinceActivity($now);

        return null !== $minutes && null !== $seconds && $seconds > $minutes * 60;
    }

    private static function validDefault(int|string|null $minutes): ?int
    {
        if (null === $minutes || '' === $minutes) {
            return null;
        }
        $value = \is_int($minutes) ? $minutes : (1 === preg_match('/\A[0-9]+\z/', $minutes) ? (int) $minutes : null);
        if (null === $value || $value < self::MIN_MINUTES || $value > self::MAX_MINUTES) {
            throw new \InvalidArgumentException(\sprintf('silverback_api_components.user.idle_timeout.default_minutes must be a whole number of minutes from %d to %d, or empty for none, got "%s".', self::MIN_MINUTES, self::MAX_MINUTES, $minutes));
        }

        return $value;
    }
}
