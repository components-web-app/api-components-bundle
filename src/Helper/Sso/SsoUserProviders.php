<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Helper\Sso;

use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Repository\Sso\SsoIdentityRepository;
use Symfony\Contracts\Service\ResetInterface;

final class SsoUserProviders implements ResetInterface
{
    /**
     * @var \WeakMap<AbstractUser, list<string>>
     */
    private \WeakMap $providers;

    public function __construct(private readonly SsoIdentityRepository $identities)
    {
        $this->providers = new \WeakMap();
    }

    /**
     * @param iterable<mixed> $users
     */
    public function prefetch(iterable $users): void
    {
        $pending = [];
        foreach ($users as $user) {
            if ($user instanceof AbstractUser && null !== $user->getId() && !isset($this->providers[$user])) {
                $pending[$user->getId()->toString()] = $user;
            }
        }
        if ([] === $pending) {
            return;
        }
        $found = array_fill_keys(array_keys($pending), []);
        foreach ($this->identities->findProvidersOfUsers(array_values($pending)) as $row) {
            $found[(string) $row['user']][] = $row['provider'];
        }
        foreach ($pending as $id => $user) {
            $this->providers[$user] = $found[$id];
        }
    }

    /**
     * @return list<string>
     */
    public function of(AbstractUser $user): array
    {
        if (null === $user->getId()) {
            return [];
        }
        if (!isset($this->providers[$user])) {
            $this->prefetch([$user]);
        }

        return $this->providers[$user] ?? [];
    }

    public function reset(): void
    {
        $this->providers = new \WeakMap();
    }
}
