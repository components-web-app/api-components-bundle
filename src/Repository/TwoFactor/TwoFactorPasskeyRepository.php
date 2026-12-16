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
use Ramsey\Uuid\Uuid;
use Silverback\ApiComponentsBundle\Entity\TwoFactor\TwoFactorPasskey;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;

/**
 * @extends ServiceEntityRepository<TwoFactorPasskey>
 */
class TwoFactorPasskeyRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TwoFactorPasskey::class);
    }

    public function deleteAllOf(AbstractUser $user): void
    {
        $this->getEntityManager()->createQuery(\sprintf('DELETE FROM %s e WHERE e.user = :user', TwoFactorPasskey::class))->setParameter('user', $user->getId(), 'uuid')->execute();
    }

    /**
     * @return list<TwoFactorPasskey>
     */
    public function findAllOf(AbstractUser $user): array
    {
        return $this->findBy(['user' => $user->getId()], ['createdAt' => 'ASC']);
    }

    public function findOneOf(AbstractUser $user, string $id): ?TwoFactorPasskey
    {
        if (!Uuid::isValid($id)) {
            return null;
        }

        return $this->findOneBy(['user' => $user->getId(), 'id' => $id]);
    }

    public function claimUse(TwoFactorPasskey $passkey, int $issuedAt, int $signCount, ?bool $backupStatus, ?bool $uvInitialized, \DateTimeImmutable $now): bool
    {
        $claimed = 1 === $this->getEntityManager()->createQuery(\sprintf('UPDATE %s p SET p.lastChallengeAt = :issuedAt, p.signCount = :signCount, p.backupStatus = :backupStatus, p.uvInitialized = :uvInitialized, p.lastUsedAt = :now WHERE p.id = :id AND (p.lastChallengeAt IS NULL OR p.lastChallengeAt < :issuedAt)', TwoFactorPasskey::class))
            ->setParameter('issuedAt', $issuedAt)
            ->setParameter('signCount', $signCount)
            ->setParameter('backupStatus', $backupStatus)
            ->setParameter('uvInitialized', $uvInitialized)
            ->setParameter('now', $now, 'datetime_immutable')
            ->setParameter('id', $passkey->getId(), 'uuid')
            ->execute();
        if ($claimed) {
            $this->getEntityManager()->refresh($passkey);
        }

        return $claimed;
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
            ->from(TwoFactorPasskey::class, 'e')
            ->andWhere('e.user IN (:users)')
            ->setParameter('users', $users)
            ->groupBy('e.user')
            ->getQuery()
            ->getSingleColumnResult();

        return array_map(static fn (mixed $id): string => (string) $id, $ids);
    }
}
