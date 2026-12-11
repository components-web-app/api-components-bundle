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

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Silverback\ApiComponentsBundle\Entity\Core\SiteConfigParameter;
use Symfony\Contracts\Service\ResetInterface;

final class IdleTimeoutSiteSetting implements ResetInterface
{
    private bool $isRead = false;
    private int|string|null $setting = null;
    /** @var list<string>|null */
    private ?array $roles = null;

    public function __construct(private readonly ManagerRegistry $registry)
    {
    }

    public static function parse(mixed $value): int|string|null
    {
        if (IdleTimeout::SITE_CONFIG_OFF === $value) {
            return IdleTimeout::SITE_CONFIG_OFF;
        }
        if (!\is_string($value) || 1 !== preg_match('/\A[0-9]{1,4}\z/', $value)) {
            return null;
        }
        $minutes = (int) $value;

        return $minutes >= IdleTimeout::MIN_MINUTES && $minutes <= IdleTimeout::MAX_MINUTES ? $minutes : null;
    }

    /**
     * @return list<string>|null
     */
    public static function parseRoles(mixed $value): ?array
    {
        if (!\is_string($value)) {
            return null;
        }
        $roles = array_map(trim(...), explode(',', $value));

        return [] === array_diff($roles, IdleTimeout::SITE_CONFIG_ROLES) ? array_values(array_unique($roles)) : null;
    }

    public function setting(): int|string|null
    {
        $this->read();

        return $this->setting;
    }

    /**
     * @return list<string>|null
     */
    public function roles(): ?array
    {
        $this->read();

        return $this->roles;
    }

    public function reset(): void
    {
        $this->isRead = false;
        $this->setting = null;
        $this->roles = null;
    }

    private function read(): void
    {
        if ($this->isRead) {
            return;
        }
        $manager = $this->registry->getManagerForClass(SiteConfigParameter::class);
        $values = $manager instanceof EntityManagerInterface ? array_column($manager->createQuery(\sprintf('SELECT p.key, p.value FROM %s p WHERE p.key IN (:keys)', SiteConfigParameter::class))
            ->setParameter('keys', [IdleTimeout::SITE_CONFIG_KEY, IdleTimeout::SITE_CONFIG_ROLES_KEY])
            ->getArrayResult(), 'value', 'key') : [];
        $this->setting = self::parse($values[IdleTimeout::SITE_CONFIG_KEY] ?? null);
        $this->roles = self::parseRoles($values[IdleTimeout::SITE_CONFIG_ROLES_KEY] ?? null);
        $this->isRead = true;
    }
}
