<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Helper\Session;

use ApiPlatform\Metadata\IriConverterInterface;
use Doctrine\ORM\EntityManager;
use Doctrine\Persistence\ManagerRegistry;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLog;
use Silverback\ApiComponentsBundle\RefreshToken\Storage\DoctrineRefreshTokenStorage;
use Silverback\ApiComponentsBundle\Repository\Core\RefreshTokenRepository;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\RefreshToken;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\Tests\Security\AttemptCounterDatabase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;

trait SessionDatabaseTrait
{
    private EntityManager $entityManager;
    private ManagerRegistry $registry;
    private MockClock $clock;
    private TokenStorage $tokenStorage;
    private RequestStack $requestStack;
    private AuditLog $auditLog;
    private DoctrineRefreshTokenStorage $storage;

    private function setUpSessionDatabase(): void
    {
        $this->entityManager = SessionTestDatabase::entityManager();
        $this->registry = AttemptCounterDatabase::registry($this->entityManager);
        $this->clock = new MockClock('now', 'UTC');
        $this->tokenStorage = new TokenStorage();
        $this->requestStack = new RequestStack();
        $iriConverter = $this->createStub(IriConverterInterface::class);
        $iriConverter->method('getIriFromResource')->willReturnCallback(SessionTestDatabase::userIri(...));
        $this->auditLog = SessionTestDatabase::auditLog($this->entityManager, $this->tokenStorage, $this->requestStack, $this->clock, $iriConverter);
        $this->storage = new DoctrineRefreshTokenStorage($this->registry, 3600, ['class' => RefreshToken::class], new RefreshTokenRepository($this->registry, RefreshToken::class));
    }

    /**
     * @param list<string> $roles
     */
    private function persistUser(string $username = 'user', array $roles = ['ROLE_USER']): User
    {
        $user = new User($username, $username . '@example.com', true, $roles, 'hash');
        $user->setCreatedAt(new \DateTimeImmutable())->setModifiedAt(new \DateTime());
        $this->entityManager->persist($user);
        $this->entityManager->flush();

        return $user;
    }

    private function persistRefreshToken(User $user, string $sessionId, string $expiresAt = '+1 hour', ?string $lastActivityAt = null, string $createdAt = 'now'): RefreshToken
    {
        $token = new RefreshToken();
        $token->setUser($user)->setSessionId($sessionId)->setCreatedAt(new \DateTimeImmutable($createdAt))->setExpiresAt(new \DateTimeImmutable($expiresAt))
            ->setLastActivityAt(null === $lastActivityAt ? null : new \DateTimeImmutable($lastActivityAt, new \DateTimeZone('UTC')));
        $this->entityManager->persist($token);
        $this->entityManager->flush();

        return $token;
    }

    /**
     * @return array<string, array{expired: bool, lastActivityAt: ?string}>
     */
    private function sessions(): array
    {
        $sessions = [];
        foreach ($this->entityManager->getConnection()->fetchAllAssociative('SELECT session_id, expired_at, last_activity_at FROM _acb_refresh_token ORDER BY session_id') as $row) {
            $sessions[(string) $row['session_id']] = ['expired' => new \DateTimeImmutable((string) $row['expired_at']) < new \DateTimeImmutable(), 'lastActivityAt' => $row['last_activity_at']];
        }

        return $sessions;
    }

    /**
     * @return list<array{event: string, outcome: string, reason: ?string, target_iri: ?string}>
     */
    private function auditRows(): array
    {
        return SessionTestDatabase::auditRows($this->entityManager);
    }
}
