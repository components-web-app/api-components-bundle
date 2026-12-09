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

use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityNotFoundException;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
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

        $em = $this->getEntityManager();
        $em->persist($refreshToken);
        $em->flush();
    }

    public function extend(UserInterface $user, string $sessionId): bool
    {
        return 1 === $this->updateLiveSession($user, $sessionId, $this->newExpiry());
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

    public function isLive(UserInterface $user, string $sessionId): bool
    {
        return 0 < (int) $this->getEntityManager()->createQueryBuilder()
            ->select('COUNT(rt)')
            ->from($this->className, 'rt')
            ->where('rt.user = :user')->setParameter('user', $user)
            ->andWhere('rt.sessionId = :sessionId')->setParameter('sessionId', $sessionId)
            ->andWhere('rt.expiresAt > :now')->setParameter('now', new \DateTimeImmutable())
            ->getQuery()
            ->getSingleScalarResult();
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
