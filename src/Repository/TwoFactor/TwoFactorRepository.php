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

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use Silverback\ApiComponentsBundle\Entity\TwoFactor\TwoFactorPasskey;
use Silverback\ApiComponentsBundle\Entity\TwoFactor\TwoFactorRecoveryCode;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;

final readonly class TwoFactorRepository
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function claimTotpStep(AbstractUser $user, int $step): bool
    {
        $claimed = 1 === $this->entityManager->createQuery(\sprintf('UPDATE %s u SET u.twoFactorLastTotpStep = :step WHERE u.id = :id AND (u.twoFactorLastTotpStep IS NULL OR u.twoFactorLastTotpStep < :step)', $this->entityManager->getClassMetadata($user::class)->rootEntityName))
            ->setParameter('step', $step)
            ->setParameter('id', $user->getId(), 'uuid')
            ->execute();
        if ($claimed) {
            $user->setTwoFactorLastTotpStep($step);
            $this->entityManager->getUnitOfWork()->setOriginalEntityProperty(spl_object_id($user), 'twoFactorLastTotpStep', $step);
        }

        return $claimed;
    }

    public function deleteRecoveryCodes(AbstractUser $user): void
    {
        $this->deleteAllOf(TwoFactorRecoveryCode::class, $user);
    }

    public function deletePasskeys(AbstractUser $user): void
    {
        $this->deleteAllOf(TwoFactorPasskey::class, $user);
    }

    public function deleteRecoveryCode(AbstractUser $user, string $hash): bool
    {
        return 1 === $this->entityManager->createQuery(\sprintf('DELETE FROM %s e WHERE e.user = :user AND e.hash = :hash', TwoFactorRecoveryCode::class))
            ->setParameter('user', $user->getId(), 'uuid')
            ->setParameter('hash', $hash)
            ->execute();
    }

    public function countRecoveryCodes(AbstractUser $user): int
    {
        return (int) $this->entityManager->createQuery(\sprintf('SELECT COUNT(e.hash) FROM %s e WHERE e.user = :user', TwoFactorRecoveryCode::class))->setParameter('user', $user->getId(), 'uuid')->getSingleScalarResult();
    }

    /**
     * @return list<TwoFactorPasskey>
     */
    public function findPasskeys(AbstractUser $user): array
    {
        return $this->entityManager->getRepository(TwoFactorPasskey::class)->findBy(['user' => $user->getId()], ['createdAt' => 'ASC']);
    }

    public function findPasskey(AbstractUser $user, string $id): ?TwoFactorPasskey
    {
        if (!Uuid::isValid($id)) {
            return null;
        }

        return $this->entityManager->getRepository(TwoFactorPasskey::class)->findOneBy(['user' => $user->getId(), 'id' => $id]);
    }

    public function claimPasskeyUse(TwoFactorPasskey $passkey, int $issuedAt, int $signCount, ?bool $backupStatus, ?bool $uvInitialized, \DateTimeImmutable $now): bool
    {
        $claimed = 1 === $this->entityManager->createQuery(\sprintf('UPDATE %s p SET p.lastChallengeAt = :issuedAt, p.signCount = :signCount, p.backupStatus = :backupStatus, p.uvInitialized = :uvInitialized, p.lastUsedAt = :now WHERE p.id = :id AND (p.lastChallengeAt IS NULL OR p.lastChallengeAt < :issuedAt)', TwoFactorPasskey::class))
            ->setParameter('issuedAt', $issuedAt)
            ->setParameter('signCount', $signCount)
            ->setParameter('backupStatus', $backupStatus)
            ->setParameter('uvInitialized', $uvInitialized)
            ->setParameter('now', $now, 'datetime_immutable')
            ->setParameter('id', $passkey->getId(), 'uuid')
            ->execute();
        if ($claimed) {
            $this->entityManager->refresh($passkey);
        }

        return $claimed;
    }

    /**
     * @param list<AbstractUser> $users
     *
     * @return list<string>
     */
    public function findUserIdsWithPasskeys(array $users): array
    {
        return $this->findUserIdsHolding(TwoFactorPasskey::class, $users);
    }

    /**
     * @param list<AbstractUser> $users
     *
     * @return list<string>
     */
    public function findUserIdsWithRecoveryCodes(array $users): array
    {
        return $this->findUserIdsHolding(TwoFactorRecoveryCode::class, $users);
    }

    /**
     * @param class-string $class
     */
    private function deleteAllOf(string $class, AbstractUser $user): void
    {
        $this->entityManager->createQuery(\sprintf('DELETE FROM %s e WHERE e.user = :user', $class))->setParameter('user', $user->getId(), 'uuid')->execute();
    }

    /**
     * @param class-string       $class
     * @param list<AbstractUser> $users
     *
     * @return list<string>
     */
    private function findUserIdsHolding(string $class, array $users): array
    {
        $ids = $this->entityManager->createQueryBuilder()
            ->select('IDENTITY(e.user) AS user')
            ->from($class, 'e')
            ->andWhere('e.user IN (:users)')
            ->setParameter('users', $users)
            ->groupBy('e.user')
            ->getQuery()
            ->getSingleColumnResult();

        return array_map(static fn (mixed $id): string => (string) $id, $ids);
    }
}
