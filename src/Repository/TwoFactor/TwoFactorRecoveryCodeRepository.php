<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Repository\TwoFactor;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Silverback\ApiComponentsBundle\Entity\TwoFactor\TwoFactorRecoveryCode;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;

/**
 * @extends ServiceEntityRepository<TwoFactorRecoveryCode>
 */
class TwoFactorRecoveryCodeRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TwoFactorRecoveryCode::class);
    }

    public function deleteAllOf(AbstractUser $user): void
    {
        $this->getEntityManager()->createQuery(\sprintf('DELETE FROM %s e WHERE e.user = :user', TwoFactorRecoveryCode::class))->setParameter('user', $user->getId(), 'uuid')->execute();
    }

    public function deleteOne(AbstractUser $user, string $hash): bool
    {
        return 1 === $this->getEntityManager()->createQuery(\sprintf('DELETE FROM %s e WHERE e.user = :user AND e.hash = :hash', TwoFactorRecoveryCode::class))
            ->setParameter('user', $user->getId(), 'uuid')
            ->setParameter('hash', $hash)
            ->execute();
    }

    public function countOf(AbstractUser $user): int
    {
        return (int) $this->getEntityManager()->createQuery(\sprintf('SELECT COUNT(e.hash) FROM %s e WHERE e.user = :user', TwoFactorRecoveryCode::class))->setParameter('user', $user->getId(), 'uuid')->getSingleScalarResult();
    }

    /**
     * @param list<AbstractUser> $users
     *
     * @return list<string>
     */
    public function findUserIdsHolding(array $users): array
    {
        $ids = $this->getEntityManager()->createQueryBuilder()
            ->select('IDENTITY(e.user) AS user')
            ->from(TwoFactorRecoveryCode::class, 'e')
            ->andWhere('e.user IN (:users)')
            ->setParameter('users', $users)
            ->groupBy('e.user')
            ->getQuery()
            ->getSingleColumnResult();

        return array_map(static fn (mixed $id): string => (string) $id, $ids);
    }
}
