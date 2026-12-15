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

use Doctrine\ORM\EntityManagerInterface;
use Silverback\ApiComponentsBundle\Entity\TwoFactor\TwoFactorPasskey;
use Silverback\ApiComponentsBundle\Entity\TwoFactor\TwoFactorRecoveryCode;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Symfony\Contracts\Service\ResetInterface;

final class TwoFactorMethods implements ResetInterface
{
    /**
     * @var \WeakMap<AbstractUser, list<string>>
     */
    private \WeakMap $methods;

    public function __construct(private readonly EntityManagerInterface $entityManager, private readonly TwoFactorStore $store, private readonly Passkeys $passkeys)
    {
        $this->methods = new \WeakMap();
    }

    /**
     * @param iterable<mixed> $users
     */
    public function prefetch(iterable $users): void
    {
        $enabled = [];
        foreach ($users as $user) {
            if ($user instanceof AbstractUser && $user->isTwoFactorEnabled() && null !== $user->getId() && !isset($this->methods[$user])) {
                $enabled[$user->getId()->toString()] = $user;
            }
        }
        if ([] === $enabled) {
            return;
        }
        $withPasskeys = $this->passkeys->isEnabled() ? $this->userIdsHolding(TwoFactorPasskey::class, $enabled) : [];
        $withRecoveryCodes = $this->userIdsHolding(TwoFactorRecoveryCode::class, $enabled);
        foreach ($enabled as $id => $user) {
            $this->methods[$user] = [
                ...(TwoFactorStore::hasTotp($user) ? [TwoFactorStore::TOTP] : []),
                ...(isset($withPasskeys[$id]) ? [TwoFactorStore::PASSKEY] : []),
                ...(isset($withRecoveryCodes[$id]) ? [TwoFactorStore::RECOVERY] : []),
            ];
        }
    }

    /**
     * @return list<string>
     */
    public function of(AbstractUser $user): array
    {
        return $this->methods[$user] ?? $this->store->methods($user, $this->passkeys->isEnabled());
    }

    public function reset(): void
    {
        $this->methods = new \WeakMap();
    }

    /**
     * @param class-string                $class
     * @param array<string, AbstractUser> $users
     *
     * @return array<string, true>
     */
    private function userIdsHolding(string $class, array $users): array
    {
        $ids = $this->entityManager->createQueryBuilder()
            ->select('IDENTITY(e.user) AS user')
            ->from($class, 'e')
            ->andWhere('e.user IN (:users)')
            ->setParameter('users', array_values($users))
            ->groupBy('e.user')
            ->getQuery()
            ->getSingleColumnResult();

        return array_fill_keys(array_map(static fn (mixed $id): string => (string) $id, $ids), true);
    }
}
