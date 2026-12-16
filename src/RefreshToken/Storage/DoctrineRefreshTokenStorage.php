<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\RefreshToken\Storage;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityNotFoundException;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\RefreshToken\RefreshToken;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * @author Vincent Chalamon <vincent@les-tilleuls.coop>
 */
final class DoctrineRefreshTokenStorage implements RefreshTokenStorageInterface
{
    private ManagerRegistry $registry;
    private int $ttl;
    private string $className;

    public function __construct(ManagerRegistry $registry, int $ttl, array $options)
    {
        $this->registry = $registry;
        $this->ttl = $ttl;

        if ($ttl < 1) {
            throw new \InvalidArgumentException(\sprintf('silverback_api_components.refresh_token.ttl must be at least 1 second, got %d.', $ttl));
        }

        if (!isset($options['class'])) {
            throw new \InvalidArgumentException('You must specify silverback_api_components.refresh.token.options.class option.');
        }

        $this->className = $options['class'];
    }

    public function create(UserInterface $user, string $sessionId): void
    {
        $className = $this->className;
        /** @var RefreshToken $refreshToken */
        $refreshToken = new $className();
        $refreshToken->setCreatedAt(new \DateTimeImmutable());
        $refreshToken->setExpiresAt($this->newExpiry());
        $refreshToken->setUser($user);
        $refreshToken->setSessionId($sessionId);
        $refreshToken->setLastActivityAt(self::utc(new \DateTimeImmutable()));

        $em = $this->getEntityManager();
        $em->persist($refreshToken);
        $em->flush();
    }

    public function extend(UserInterface $user, string $sessionId, ?\DateTimeImmutable $notAfter = null): bool
    {
        $expiresAt = $this->newExpiry();

        return 1 === $this->updateLiveSession($user, $sessionId, null === $notAfter ? $expiresAt : min($expiresAt, $notAfter));
    }

    public function expire(UserInterface $user, string $sessionId): void
    {
        $this->updateLiveSession($user, $sessionId, self::ended());
    }

    public function expireAll(UserInterface $user, ?string $exceptSessionId = null): void
    {
        $query = $this->updateLiveTokens(self::ended())->andWhere('rt.user = :user')->setParameter('user', $user);
        if (null !== $exceptSessionId) {
            $query->andWhere('rt.sessionId IS NULL OR rt.sessionId <> :sessionId')->setParameter('sessionId', $exceptSessionId);
        }
        $query->getQuery()->execute();
    }

    public function findLive(UserInterface $user, string $sessionId): ?LiveSession
    {
        $entityManager = $this->getEntityManager();
        $query = $entityManager->createQueryBuilder()
            ->select('rt.lastActivityAt', 'rt.createdAt')
            ->from($this->className, 'rt')
            ->where('rt.user = :user')->setParameter('user', $user)
            ->andWhere('rt.sessionId = :sessionId')->setParameter('sessionId', $sessionId)
            ->andWhere('rt.expiresAt > :now')->setParameter('now', new \DateTimeImmutable())
            ->setMaxResults(1);
        $withUser = is_a($entityManager->getClassMetadata($this->className)->getAssociationTargetClass('user'), AbstractUser::class, true);
        if ($withUser) {
            $query->join('rt.user', 'u')->addSelect('u.roles', 'u.idleTimeoutMinutes', 'u.enabled', 'u.twoFactorEnabled', 'u.twoFactorSetupSkippedAt');
        }
        $rows = $query->getQuery()->getArrayResult();
        if ([] === $rows) {
            return null;
        }
        $row = $rows[0];

        return new LiveSession(
            self::utcWallClock($row['lastActivityAt']),
            $withUser ? array_values($row['roles']) : null,
            $withUser ? $row['idleTimeoutMinutes'] : null,
            $row['createdAt'],
            $withUser ? new LiveSessionUser((bool) $row['enabled'], (bool) $row['twoFactorEnabled'], self::utcWallClock($row['twoFactorSetupSkippedAt'])) : null,
        );
    }

    private static function utcWallClock(mixed $value): ?\DateTimeImmutable
    {
        return $value instanceof \DateTimeInterface ? new \DateTimeImmutable($value->format('Y-m-d H:i:s'), new \DateTimeZone('UTC')) : null;
    }

    public function recordActivity(UserInterface $user, string $sessionId, \DateTimeImmutable $at): void
    {
        $at = self::utc($at);
        $this->getEntityManager()->createQueryBuilder()
            ->update($this->className, 'rt')
            ->set('rt.lastActivityAt', ':at')->setParameter('at', $at, Types::DATETIME_IMMUTABLE)
            ->where('rt.user = :user')->setParameter('user', $user)
            ->andWhere('rt.sessionId = :sessionId')->setParameter('sessionId', $sessionId)
            ->andWhere('rt.lastActivityAt IS NULL OR rt.lastActivityAt <= :due')->setParameter('due', $at->sub(new \DateInterval(\sprintf('PT%dS', LiveSession::ACTIVITY_PRECISION_SECONDS))), Types::DATETIME_IMMUTABLE)
            ->getQuery()
            ->execute();
    }

    public function expireAllUsers(): void
    {
        $this->updateLiveTokens(self::ended())->getQuery()->execute();
    }

    private function updateLiveSession(UserInterface $user, string $sessionId, \DateTimeImmutable $expiresAt): int
    {
        return $this->updateLiveTokens($expiresAt)
            ->andWhere('rt.user = :user')->setParameter('user', $user)
            ->andWhere('rt.sessionId = :sessionId')->setParameter('sessionId', $sessionId)
            ->getQuery()
            ->execute();
    }

    private function updateLiveTokens(\DateTimeImmutable $expiresAt): QueryBuilder
    {
        return $this->getEntityManager()->createQueryBuilder()
            ->update($this->className, 'rt')
            ->set('rt.expiresAt', ':expiresAt')->setParameter('expiresAt', $expiresAt)
            ->set('rt.version', 'rt.version + 1')
            ->where('rt.expiresAt > :now')->setParameter('now', new \DateTimeImmutable());
    }

    private function newExpiry(): \DateTimeImmutable
    {
        return new \DateTimeImmutable("$this->ttl seconds");
    }

    private static function utc(\DateTimeImmutable $at): \DateTimeImmutable
    {
        return $at->setTimezone(new \DateTimeZone('UTC'));
    }

    private static function ended(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('-1 day');
    }

    private function getEntityManager(): EntityManager
    {
        /** @var EntityManager|null $em */
        $em = $this->registry->getManagerForClass($this->className);
        if (!$em) {
            throw new EntityNotFoundException('No entity found for class RefreshToken::class.');
        }

        return $em;
    }
}
