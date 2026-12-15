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

use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Contracts\Service\ResetInterface;

final class TwoFactorProof implements ResetInterface
{
    public const string CLAIM = 'tfa';

    private ?string $userIdentifier = null;

    public function prove(UserInterface $user): void
    {
        $this->userIdentifier = $user->getUserIdentifier();
    }

    public function isProven(UserInterface $user): bool
    {
        return null !== $this->userIdentifier && $this->userIdentifier === $user->getUserIdentifier();
    }

    public function reset(): void
    {
        $this->userIdentifier = null;
    }
}
