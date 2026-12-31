<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Security\User;

use Lexik\Bundle\JWTAuthenticationBundle\Security\User\JWTUserInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Security\User\PayloadAwareUserProviderInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Contracts\Service\ResetInterface;

final class JWTUserProvider implements PayloadAwareUserProviderInterface, ResetInterface
{
    /** @var array<string, UserInterface> */
    private array $users = [];

    /**
     * @param class-string<JWTUserInterface> $class
     */
    public function __construct(private readonly string $class)
    {
    }

    public function loadUserByIdentifier(string $identifier, array $payload = []): UserInterface
    {
        return $this->loadUserByIdentifierAndPayload($identifier, $payload);
    }

    public function loadUserByIdentifierAndPayload(string $identifier, array $payload): UserInterface
    {
        return $this->users[$identifier] ??= $this->class::createFromPayload($identifier, $payload);
    }

    public function supportsClass(string $class): bool
    {
        return is_a($class, JWTUserInterface::class, true);
    }

    public function refreshUser(UserInterface $user): UserInterface
    {
        return $user;
    }

    public function reset(): void
    {
        $this->users = [];
    }
}
