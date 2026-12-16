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
use Silverback\ApiComponentsBundle\Repository\TwoFactor\TwoFactorPasskeyRepository;
use Silverback\ApiComponentsBundle\Repository\TwoFactor\TwoFactorRecoveryCodeRepository;
use Symfony\Contracts\Service\ResetInterface;

final class TwoFactorMethods implements ResetInterface
{
    /**
     * @var \WeakMap<AbstractUser, list<string>>
     */
    private \WeakMap $methods;

    public function __construct(private readonly TwoFactorPasskeyRepository $passkeyRepository, private readonly TwoFactorRecoveryCodeRepository $recoveryCodeRepository, private readonly TwoFactorStore $store, private readonly Passkeys $passkeys)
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
        $withPasskeys = $this->passkeys->isEnabled() ? array_fill_keys($this->passkeyRepository->findUserIdsHolding(array_values($enabled)), true) : [];
        $withRecoveryCodes = array_fill_keys($this->recoveryCodeRepository->findUserIdsHolding(array_values($enabled)), true);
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
}
