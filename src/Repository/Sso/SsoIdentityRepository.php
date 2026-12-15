<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Repository\Sso;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;
use Silverback\ApiComponentsBundle\Entity\Sso\SsoIdentity;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;

final readonly class SsoIdentityRepository
{
    public function __construct(private ManagerRegistry $registry)
    {
    }

    /**
     * @return array{account: array{ssoOnly: mixed, password: mixed}|null, providers: list<mixed>}
     */
    public function lockSignInWays(AbstractUser $user): array
    {
        $manager = $this->manager();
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

        return ['account' => $accounts[0] ?? null, 'providers' => array_values($providers)];
    }

    /**
     * @param list<AbstractUser> $users
     *
     * @return list<array{user: mixed, provider: string}>
     */
    public function findProvidersOfUsers(array $users): array
    {
        return $this->manager()->createQueryBuilder()
            ->select('IDENTITY(i.user) AS user', 'i.provider AS provider')
            ->from(SsoIdentity::class, 'i')
            ->where('i.user IN (:users)')
            ->setParameter('users', $users)
            ->orderBy('i.provider')
            ->getQuery()
            ->getArrayResult();
    }

    private function manager(): EntityManagerInterface
    {
        $manager = $this->registry->getManagerForClass(SsoIdentity::class);
        \assert($manager instanceof EntityManagerInterface);

        return $manager;
    }
}
