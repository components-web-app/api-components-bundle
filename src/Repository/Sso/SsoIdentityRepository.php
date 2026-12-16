<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Repository\Sso;

use Cwa\ApiBundle\Entity\Sso\SsoIdentity;
use Cwa\ApiBundle\Entity\User\AbstractUser;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<SsoIdentity>
 */
class SsoIdentityRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SsoIdentity::class);
    }

    /**
     * @return list<mixed>
     */
    public function lockProvidersOf(AbstractUser $user): array
    {
        return array_values($this->getEntityManager()->createQueryBuilder()
            ->select('i.provider')
            ->from(SsoIdentity::class, 'i')
            ->where('IDENTITY(i.user) = :id')
            ->setParameter('id', (string) $user->getId())
            ->orderBy('i.id')
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getSingleColumnResult());
    }

    /**
     * @param list<AbstractUser> $users
     *
     * @return list<array{user: mixed, provider: string}>
     */
    public function findProvidersOfUsers(array $users): array
    {
        return $this->getEntityManager()->createQueryBuilder()
            ->select('IDENTITY(i.user) AS user', 'i.provider AS provider')
            ->from(SsoIdentity::class, 'i')
            ->where('i.user IN (:users)')
            ->setParameter('users', $users)
            ->orderBy('i.provider')
            ->getQuery()
            ->getArrayResult();
    }
}
