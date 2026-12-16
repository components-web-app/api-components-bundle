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

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\Persistence\ManagerRegistry;
use Silverback\ApiComponentsBundle\Entity\Sso\SsoIdentity;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;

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
