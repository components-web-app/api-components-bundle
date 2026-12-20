<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Command;

use Cwa\ApiBundle\Entity\User\AbstractUser;
use Cwa\ApiBundle\Repository\User\UserRepositoryInterface;
use Doctrine\ORM\NonUniqueResultException;

final class InMemoryUserRepository implements UserRepositoryInterface
{
    /**
     * @param AbstractUser[] $users
     */
    public function __construct(private readonly array $users)
    {
    }

    public function findOneByEmail(string $value): ?AbstractUser
    {
        foreach ($this->users as $user) {
            if (strtolower((string) $user->getEmailAddress()) === strtolower($value)) {
                return $user;
            }
        }

        return null;
    }

    public function findOneWithPasswordResetToken(string $username): ?AbstractUser
    {
        return null;
    }

    public function findOneByUsernameAndNewEmailAddress(string $username, string $email): ?AbstractUser
    {
        foreach ($this->matches(static fn (AbstractUser $user): string => $user->getUsername(), $username) as $user) {
            if (strtolower((string) $user->getNewEmailAddress()) === strtolower(trim($email))) {
                return $user;
            }
        }

        return null;
    }

    public function loadUserByIdentifier(string $identifier): ?AbstractUser
    {
        $matches = $this->matches(static fn (AbstractUser $user): string => $user->getUsername(), $identifier)
            ?: $this->matches(static fn (AbstractUser $user): string => (string) $user->getEmailAddress(), $identifier);

        if (\count($matches) > 1) {
            throw new NonUniqueResultException();
        }

        return $matches[0] ?? null;
    }

    public function findExistingUserByNewEmail(AbstractUser $user): ?AbstractUser
    {
        return null;
    }

    public function findEnabledAccountStates(): iterable
    {
        return [];
    }

    public function lockAccountStates(array $ids): array
    {
        return [];
    }

    public function isUsernameOfAnotherUser(string $value, AbstractUser $user): bool
    {
        return [] !== array_filter($this->matches(static fn (AbstractUser $other): string => $other->getUsername(), $value), static fn (AbstractUser $other): bool => $other !== $user);
    }

    public function isEmailAddressOfAnotherUser(string $value, AbstractUser $user): bool
    {
        return [] !== array_filter($this->matches(static fn (AbstractUser $other): string => (string) $other->getEmailAddress(), $value), static fn (AbstractUser $other): bool => $other !== $user);
    }

    /**
     * @param \Closure(AbstractUser): string $field
     *
     * @return list<AbstractUser>
     */
    private function matches(\Closure $field, string $value): array
    {
        return array_values(array_filter($this->users, static fn (AbstractUser $user): bool => strtolower($field($user)) === strtolower(trim($value))));
    }
}
