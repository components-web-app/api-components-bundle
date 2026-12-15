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

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\NonUniqueResultException;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Clock\ClockInterface;
use Silverback\ApiComponentsBundle\Entity\Sso\SsoIdentity;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Helper\Sso\Provider\ProviderIdentity;
use Silverback\ApiComponentsBundle\Repository\User\UserRepositoryInterface;
use Silverback\ApiComponentsBundle\Security\AdminRoles;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;

final readonly class SsoAccounts
{
    public const string LINKED = 'linked';
    public const string ALREADY_LINKED = 'already_linked';
    public const string PROVIDER_LINKED = 'provider_linked';

    public function __construct(
        private ManagerRegistry $registry,
        private UserRepositoryInterface $users,
        private RoleHierarchyInterface $roleHierarchy,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return list<SsoIdentity>
     */
    public function identities(AbstractUser $user): array
    {
        $manager = $this->manager();
        if (null === $manager) {
            return [];
        }

        return $manager->getRepository(SsoIdentity::class)->findBy(['user' => $user], ['provider' => 'ASC']);
    }

    public function identity(AbstractUser $user, string $provider): ?SsoIdentity
    {
        return $this->manager()?->getRepository(SsoIdentity::class)->findOneBy(['user' => $user, 'provider' => $provider]);
    }

    public function linkFor(string $provider, ProviderIdentity $identity): ?SsoIdentity
    {
        $link = $this->manager()?->getRepository(SsoIdentity::class)->findOneBy(['provider' => $provider, 'subject' => $identity->subject]);
        if (!$link instanceof SsoIdentity) {
            return null;
        }
        $link->emailAddress = $identity->email;
        $link->lastUsedAt = $this->clock->now();
        $this->trustVerifiedEmail($link->user, $identity);

        return $link;
    }

    public function autoLinkCandidate(ProviderIdentity $identity): ?AbstractUser
    {
        if (!$identity->isAutoLinkAllowed || null === $identity->verifiedEmail) {
            return null;
        }
        try {
            $user = $this->users->findOneByEmail($identity->verifiedEmail);
        } catch (NonUniqueResultException) {
            return null;
        }
        if (null === $user || !$user->isEmailAddressVerified() || !self::isSameEmail($user->getEmailAddress(), $identity->verifiedEmail)) {
            return null;
        }

        return $user;
    }

    public function isAdmin(AbstractUser $user): bool
    {
        return $this->reachesAdmin($user->getRoles());
    }

    /**
     * @param array<array-key, mixed> $roles
     */
    public function reachesAdmin(array $roles): bool
    {
        return [] !== array_intersect([AdminRoles::CMS_ADMIN, AdminRoles::USER_ADMIN], $this->roleHierarchy->getReachableRoleNames(array_values(array_filter($roles, \is_string(...)))));
    }

    public function link(AbstractUser $user, string $provider, ProviderIdentity $identity, bool $isAutoLinked = false): string
    {
        $manager = $this->manager();
        \assert(null !== $manager);
        $existing = $manager->getRepository(SsoIdentity::class)->findOneBy(['provider' => $provider, 'subject' => $identity->subject]);
        if ($existing instanceof SsoIdentity) {
            if (!$existing->user->getId()?->equals($user->getId())) {
                return self::ALREADY_LINKED;
            }
            $existing->autoLinked = $existing->autoLinked && $isAutoLinked;

            return self::LINKED;
        }
        if (null !== $this->identity($user, $provider)) {
            return self::PROVIDER_LINKED;
        }
        $link = new SsoIdentity($user, $provider, $identity->subject, $identity->email, $this->clock->now());
        $link->lastUsedAt = $this->clock->now();
        $link->autoLinked = $isAutoLinked;
        $manager->persist($link);
        $this->trustVerifiedEmail($user, $identity);

        return self::LINKED;
    }

    public function unlink(SsoIdentity $identity): void
    {
        $this->manager()?->remove($identity);
    }

    public function lockAndHasOtherWayToSignIn(AbstractUser $user, string $provider): bool
    {
        $manager = $this->manager();
        \assert(null !== $manager);
        $accounts = $manager->createQueryBuilder()
            ->select('u.ssoOnly', 'u.password')
            ->from($manager->getClassMetadata($user::class)->rootEntityName, 'u')
            ->where('u.id = :id')
            ->setParameter('id', (string) $user->getId())
            ->getQuery()
            ->setHint(Query::HINT_FORCE_PARTIAL_LOAD, true)
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getArrayResult();
        $providers = $manager->createQueryBuilder()
            ->select('i.provider')
            ->from(SsoIdentity::class, 'i')
            ->where('IDENTITY(i.user) = :id')
            ->setParameter('id', (string) $user->getId())
            ->orderBy('i.id')
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getSingleColumnResult();
        $account = $accounts[0] ?? null;
        if (null === $account) {
            return false;
        }
        if (true !== $account['ssoOnly'] && !\in_array($account['password'], [null, ''], true)) {
            return true;
        }

        return array_any($providers, static fn (mixed $linked): bool => $linked !== $provider);
    }

    private function trustVerifiedEmail(AbstractUser $user, ProviderIdentity $identity): void
    {
        if (!$user->isEmailAddressVerified() && null !== $identity->verifiedEmail && self::isSameEmail($user->getEmailAddress(), $identity->verifiedEmail)) {
            $user->setEmailAddressVerified(true);
        }
    }

    private static function isSameEmail(?string $stored, string $given): bool
    {
        return null !== $stored && mb_strtolower(trim($stored)) === mb_strtolower(trim($given));
    }

    private function manager(): ?EntityManagerInterface
    {
        $manager = $this->registry->getManagerForClass(SsoIdentity::class);

        return $manager instanceof EntityManagerInterface ? $manager : null;
    }
}
