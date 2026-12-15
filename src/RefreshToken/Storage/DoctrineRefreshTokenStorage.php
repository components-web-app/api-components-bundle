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
use Doctrine\Persistence\ManagerRegistry;
use Silverback\ApiComponentsBundle\RefreshToken\RefreshToken;
use Silverback\ApiComponentsBundle\Repository\Core\RefreshTokenRepository;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * @author Vincent Chalamon <vincent@les-tilleuls.coop>
 */
final class DoctrineRefreshTokenStorage implements RefreshTokenStorageInterface
{
    private ManagerRegistry $registry;
    private int $ttl;
    private string $className;
    private ?RefreshTokenRepository $tokens = null;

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

        return 1 === $this->tokens()->updateLiveSessionExpiry($user, $sessionId, null === $notAfter ? $expiresAt : min($expiresAt, $notAfter), new \DateTimeImmutable());
    }

    public function expire(UserInterface $user, string $sessionId): void
    {
        $this->tokens()->updateLiveSessionExpiry($user, $sessionId, self::ended(), new \DateTimeImmutable());
    }

    public function expireAll(UserInterface $user, ?string $exceptSessionId = null): void
    {
        $this->tokens()->expireLiveSessionsOf($user, self::ended(), new \DateTimeImmutable(), $exceptSessionId);
    }

    public function findLive(UserInterface $user, string $sessionId): ?LiveSession
    {
        return $this->tokens()->findLiveSession($user, $sessionId, new \DateTimeImmutable());
    }

    public function recordActivity(UserInterface $user, string $sessionId, \DateTimeImmutable $at): void
    {
        $at = self::utc($at);
        $this->tokens()->recordActivity($user, $sessionId, $at, $at->sub(new \DateInterval(\sprintf('PT%dS', LiveSession::ACTIVITY_PRECISION_SECONDS))));
    }

    public function expireAllUsers(): void
    {
        $this->tokens()->expireAllLiveSessions(self::ended(), new \DateTimeImmutable());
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

    private function tokens(): RefreshTokenRepository
    {
        return $this->tokens ??= new RefreshTokenRepository($this->registry, $this->className);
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
