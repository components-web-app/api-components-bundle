<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Mcp\SignIn;

use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Psr\Clock\ClockInterface;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLog;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Entity\AssistantAuthorizationRequest;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Entity\AssistantConnection;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Entity\AssistantCredential;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Entity\CredentialType;
use Symfony\Component\Security\Core\Exception\AccountStatusException;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;
use Symfony\Component\Security\Core\User\UserCheckerInterface;

final readonly class Connections
{
    public const string REASON_USER = 'user';
    public const string REASON_HOST_REMOVED = 'host_removed';
    public const string REASON_PASSWORD_CHANGED = 'password_changed';
    public const string REASON_ACCOUNT_DISABLED = 'account_disabled';
    public const string REASON_REFRESH_REFUSED = 'refresh_refused';
    public const string REASON_TOKEN_REUSED = 'token_reused';
    public const string REASON_TWO_FACTOR_CHANGED = 'two_factor_changed';
    public const string REASON_SIGNED_OUT_EVERYWHERE = 'signed_out_everywhere';

    private const int LAST_USED_PRECISION_SECONDS = 60;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
        private AllowedHosts $allowedHosts,
        private UserCheckerInterface $userChecker,
        private RoleHierarchyInterface $roleHierarchy,
        private SignInUrls $urls,
        private ?AuditLog $auditLog = null,
    ) {
    }

    public function create(AbstractUser $user, AssistantAuthorizationRequest $request, bool $liveChanges = false): AssistantConnection
    {
        $connection = new AssistantConnection($user, $request->clientName, $request->clientHost, $request->redirectHost, $request->redirectUri, $request->resource, $this->clock->now());
        $connection->liveChanges = $liveChanges;
        $this->entityManager->persist($connection);
        $this->entityManager->flush();

        return $connection;
    }

    /**
     * @return list<AssistantConnection>
     */
    public function of(AbstractUser $user): array
    {
        return $this->entityManager->createQuery(\sprintf(
            'SELECT c FROM %s c WHERE c.user = :user AND c.id IN (SELECT IDENTITY(t.connection) FROM %s t WHERE t.type = :refresh AND t.usedAt IS NULL AND t.expiresAt > :now) ORDER BY c.createdAt DESC, c.id ASC',
            AssistantConnection::class,
            AssistantCredential::class,
        ))
            ->setParameter('user', $user->getId(), 'uuid')
            ->setParameter('refresh', CredentialType::Refresh)
            ->setParameter('now', $this->clock->now(), 'datetime_immutable')
            ->getResult();
    }

    public function find(AbstractUser $user, string $id): ?AssistantConnection
    {
        foreach ($this->of($user) as $connection) {
            if ((string) $connection->getId() === $id) {
                return $connection;
            }
        }

        return null;
    }

    public function setLiveChanges(AssistantConnection $connection, bool $liveChanges): void
    {
        $connection->liveChanges = $liveChanges;
        $this->entityManager->flush();
    }

    public function addCredential(string $connectionId, CredentialType $type, #[\SensitiveParameter] string $identifier, \DateTimeImmutable $expiresAt): bool
    {
        $connection = $this->entityManager->find(AssistantConnection::class, $connectionId);
        if (null === $connection) {
            return false;
        }
        $this->entityManager->persist(new AssistantCredential($identifier, $type, $connection, $expiresAt));
        try {
            $this->entityManager->flush();
        } catch (ForeignKeyConstraintViolationException) {
            return false;
        }

        return true;
    }

    public function useOnce(CredentialType $type, #[\SensitiveParameter] string $identifier): bool
    {
        $isFirstUse = 1 === $this->entityManager->createQuery(\sprintf('UPDATE %s t SET t.usedAt = :now WHERE t.hash = :hash AND t.type = :type AND t.usedAt IS NULL', AssistantCredential::class))
            ->setParameter('now', $this->clock->now(), 'datetime_immutable')
            ->setParameter('hash', AssistantCredential::hash($identifier))
            ->setParameter('type', $type)
            ->execute();
        if (!$isFirstUse) {
            $connection = $this->findCredential($type, $identifier)?->connection;
            null !== $connection && $this->end((string) $connection->getId(), self::REASON_TOKEN_REUSED);
        }

        return $isFirstUse;
    }

    public function deleteAccessToken(#[\SensitiveParameter] string $identifier): void
    {
        $this->entityManager->createQuery(\sprintf('DELETE FROM %s t WHERE t.hash = :hash AND t.type = :type', AssistantCredential::class))
            ->setParameter('hash', AssistantCredential::hash($identifier))
            ->setParameter('type', CredentialType::Access)
            ->execute();
    }

    public function findByAccessToken(#[\SensitiveParameter] string $identifier): ?AssistantConnection
    {
        $credential = $this->findCredential(CredentialType::Access, $identifier);
        if (null === $credential || $credential->expiresAt <= $this->clock->now() || !$this->isActive($credential->connection)) {
            return null;
        }

        return $credential->connection;
    }

    public function canRefresh(string $connectionId): bool
    {
        $connection = $this->entityManager->find(AssistantConnection::class, $connectionId);

        return null !== $connection
            && $this->isActive($connection)
            && \in_array(SignInUrls::ROLE, $this->roleHierarchy->getReachableRoleNames($connection->user->getRoles()), true);
    }

    public function markUsed(AssistantConnection $connection): void
    {
        $now = $this->clock->now();
        $this->entityManager->createQuery(\sprintf('UPDATE %s c SET c.lastUsedAt = :now WHERE c.id = :id AND (c.lastUsedAt IS NULL OR c.lastUsedAt < :before)', AssistantConnection::class))
            ->setParameter('now', $now, 'datetime_immutable')
            ->setParameter('before', $now->modify(\sprintf('-%d seconds', self::LAST_USED_PRECISION_SECONDS)), 'datetime_immutable')
            ->setParameter('id', $connection->getId(), 'uuid')
            ->execute();
    }

    public function end(string $connectionId, string $reason): void
    {
        $this->delete($reason, 'c.id = :id', ['id' => $connectionId]);
    }

    public function disconnect(AbstractUser $user, string $id): bool
    {
        return 1 === $this->delete(self::REASON_USER, 'c.id = :id AND c.user = :user', ['id' => $id, 'user' => $user->getId()]);
    }

    public function disconnectHost(AbstractUser $user, string $host): void
    {
        $this->delete(self::REASON_HOST_REMOVED, 'c.user = :user AND c.redirectHost = :host', ['user' => $user->getId()], $host);
    }

    public function disconnectAll(AbstractUser $user, string $reason): void
    {
        $this->delete($reason, 'c.user = :user', ['user' => $user->getId()]);
    }

    public function purgeExpired(): int
    {
        $now = $this->clock->now();
        $deleted = 0;
        foreach ([
            \sprintf('DELETE FROM %s r WHERE r.expiresAt <= :now', AssistantAuthorizationRequest::class),
            \sprintf('DELETE FROM %s t WHERE t.expiresAt <= :now', AssistantCredential::class),
        ] as $dql) {
            $deleted += $this->entityManager->createQuery($dql)->setParameter('now', $now, 'datetime_immutable')->execute();
        }

        return $deleted + $this->entityManager->createQuery(\sprintf('DELETE FROM %s c WHERE c.createdAt < :before AND c.id NOT IN (SELECT IDENTITY(t.connection) FROM %s t)', AssistantConnection::class, AssistantCredential::class))
            ->setParameter('before', $now->modify('-1 hour'), 'datetime_immutable')
            ->execute();
    }

    private function isActive(AssistantConnection $connection): bool
    {
        try {
            $this->userChecker->checkPreAuth($connection->user);
        } catch (AccountStatusException) {
            return false;
        }

        return $this->urls->endpoint() === $connection->resource && $this->allowedHosts->isAllowed($connection->user, $connection->redirectHost);
    }

    private function findCredential(CredentialType $type, #[\SensitiveParameter] string $identifier): ?AssistantCredential
    {
        return $this->entityManager->createQuery(\sprintf('SELECT t, c, u FROM %s t JOIN t.connection c JOIN c.user u WHERE t.hash = :hash AND t.type = :type', AssistantCredential::class))
            ->setParameter('hash', AssistantCredential::hash($identifier))
            ->setParameter('type', $type)
            ->getOneOrNullResult();
    }

    /**
     * @param array<string, mixed> $ids
     */
    private function delete(string $reason, string $condition, array $ids, ?string $host = null): int
    {
        $bind = static function (Query $query) use ($ids, $host): Query {
            foreach ($ids as $name => $id) {
                $query->setParameter($name, $id, 'uuid');
            }
            null !== $host && $query->setParameter('host', $host);

            return $query;
        };
        $disconnected = null === $this->auditLog ? [] : $bind($this->entityManager->createQuery(\sprintf('SELECT c.id AS id, c.clientName AS clientName, IDENTITY(c.user) AS user FROM %s c WHERE %s', AssistantConnection::class, $condition)))->getScalarResult();
        $deleted = $bind($this->entityManager->createQuery(\sprintf('DELETE FROM %s c WHERE %s', AssistantConnection::class, $condition)))->execute();
        if ($deleted > 0 && null !== $this->auditLog) {
            $userClass = $this->entityManager->getClassMetadata(AssistantConnection::class)->getAssociationTargetClass('user');
            foreach ($disconnected as $connection) {
                $this->auditLog->record(AuditLog::ASSISTANT_DISCONNECTED, $this->entityManager->find($userClass, $connection['user']), reason: $reason, assistant: [(string) $connection['id'], $connection['clientName']]);
            }
        }

        return $deleted;
    }
}
