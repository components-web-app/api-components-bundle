<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Repository\Core;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractRefreshToken;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Exception\InvalidArgumentException;
use Silverback\ApiComponentsBundle\RefreshToken\Storage\LiveSession;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * @author Daniel West <daniel@silverback.is>
 *
 * @method AbstractRefreshToken|null find($id, $lockMode = null, $lockVersion = null)
 * @method AbstractRefreshToken|null findOneBy(array $criteria, array $orderBy = null)
 * @method AbstractRefreshToken[]    findAll()
 * @method AbstractRefreshToken[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class RefreshTokenRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry, string $entityClass)
    {
        if (!is_subclass_of($entityClass, AbstractRefreshToken::class)) {
            throw new InvalidArgumentException(\sprintf('The entity class `%s` used for the repository `%s` must be a subclass of `%s`', $entityClass, __CLASS__, AbstractRefreshToken::class));
        }
        parent::__construct($registry, $entityClass);
    }

    public function updateLiveSessionExpiry(UserInterface $user, string $sessionId, \DateTimeImmutable $expiresAt, \DateTimeImmutable $now): int
    {
        return $this->updateLiveTokens($expiresAt, $now)
            ->andWhere('rt.user = :user')->setParameter('user', $user)
            ->andWhere('rt.sessionId = :sessionId')->setParameter('sessionId', $sessionId)
            ->getQuery()
            ->execute();
    }

    public function expireLiveSessionsOf(UserInterface $user, \DateTimeImmutable $expiresAt, \DateTimeImmutable $now, ?string $exceptSessionId = null): void
    {
        $query = $this->updateLiveTokens($expiresAt, $now)->andWhere('rt.user = :user')->setParameter('user', $user);
        if (null !== $exceptSessionId) {
            $query->andWhere('rt.sessionId IS NULL OR rt.sessionId <> :sessionId')->setParameter('sessionId', $exceptSessionId);
        }
        $query->getQuery()->execute();
    }

    public function expireAllLiveSessions(\DateTimeImmutable $expiresAt, \DateTimeImmutable $now): void
    {
        $this->updateLiveTokens($expiresAt, $now)->getQuery()->execute();
    }

    public function findLiveSession(UserInterface $user, string $sessionId, \DateTimeImmutable $now): ?LiveSession
    {
        $query = $this->getEntityManager()->createQueryBuilder()
            ->select('rt.lastActivityAt', 'rt.createdAt')
            ->from($this->getEntityName(), 'rt')
            ->where('rt.user = :user')->setParameter('user', $user)
            ->andWhere('rt.sessionId = :sessionId')->setParameter('sessionId', $sessionId)
            ->andWhere('rt.expiresAt > :now')->setParameter('now', $now)
            ->setMaxResults(1);
        $withUser = is_a($this->getClassMetadata()->getAssociationTargetClass('user'), AbstractUser::class, true);
        if ($withUser) {
            $query->join('rt.user', 'u')->addSelect('u.roles', 'u.idleTimeoutMinutes');
        }
        $rows = $query->getQuery()->getArrayResult();
        if ([] === $rows) {
            return null;
        }
        $row = $rows[0];
        $lastActivityAt = $row['lastActivityAt'];

        return new LiveSession(
            $lastActivityAt instanceof \DateTimeInterface ? new \DateTimeImmutable($lastActivityAt->format('Y-m-d H:i:s'), new \DateTimeZone('UTC')) : null,
            $withUser ? array_values($row['roles']) : null,
            $withUser ? $row['idleTimeoutMinutes'] : null,
            $row['createdAt'],
        );
    }

    public function recordActivity(UserInterface $user, string $sessionId, \DateTimeImmutable $at, \DateTimeImmutable $due): void
    {
        $this->getEntityManager()->createQueryBuilder()
            ->update($this->getEntityName(), 'rt')
            ->set('rt.lastActivityAt', ':at')->setParameter('at', $at, Types::DATETIME_IMMUTABLE)
            ->where('rt.user = :user')->setParameter('user', $user)
            ->andWhere('rt.sessionId = :sessionId')->setParameter('sessionId', $sessionId)
            ->andWhere('rt.lastActivityAt IS NULL OR rt.lastActivityAt <= :due')->setParameter('due', $due, Types::DATETIME_IMMUTABLE)
            ->getQuery()
            ->execute();
    }

    private function updateLiveTokens(\DateTimeImmutable $expiresAt, \DateTimeImmutable $now): QueryBuilder
    {
        return $this->getEntityManager()->createQueryBuilder()
            ->update($this->getEntityName(), 'rt')
            ->set('rt.expiresAt', ':expiresAt')->setParameter('expiresAt', $expiresAt)
            ->set('rt.version', 'rt.version + 1')
            ->where('rt.expiresAt > :now')->setParameter('now', $now);
    }
}
