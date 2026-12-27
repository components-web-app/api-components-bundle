<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Helper\Privacy;

use ApiPlatform\Metadata\IriConverterInterface;
use Cwa\ApiBundle\ChangeHistory\Entity\ChangeHistoryContributor;
use Cwa\ApiBundle\ChangeHistory\Entity\ChangeHistoryEntry;
use Cwa\ApiBundle\Doctrine\Extension\ORM\TablePrefixExtension;
use Cwa\ApiBundle\Entity\AuditLog\AuditLogEntry;
use Cwa\ApiBundle\Entity\Sso\SsoIdentity;
use Cwa\ApiBundle\Entity\TwoFactor\TwoFactorPasskey;
use Cwa\ApiBundle\Entity\User\AbstractUser;
use Cwa\ApiBundle\EventListener\Doctrine\MappedSuperclassDiscriminatorMapListener;
use Cwa\ApiBundle\EventListener\Privacy\UserDeletionListener;
use Cwa\ApiBundle\Helper\AuditLog\AuditLog;
use Cwa\ApiBundle\Helper\AuditLog\AuditLogReader;
use Cwa\ApiBundle\Helper\AuditLog\AuditLogRecord;
use Cwa\ApiBundle\Helper\AuditLog\AuditLogWriter;
use Cwa\ApiBundle\Helper\Privacy\PersonalDataExport;
use Cwa\ApiBundle\Helper\Privacy\UserDeleter;
use Cwa\ApiBundle\Helper\Privacy\UserErasure;
use Cwa\ApiBundle\Helper\Session\IdleTimeout;
use Cwa\ApiBundle\Helper\Session\SignOutEverywhere;
use Cwa\ApiBundle\Helper\User\ActiveSuperAdmins;
use Cwa\ApiBundle\Mcp\SignIn\AllowedHosts;
use Cwa\ApiBundle\Mcp\SignIn\Connections;
use Cwa\ApiBundle\Mcp\SignIn\Entity\AssistantAllowedHost;
use Cwa\ApiBundle\Mcp\SignIn\Entity\AssistantConnection;
use Cwa\ApiBundle\Mcp\SignIn\Entity\AssistantCredential;
use Cwa\ApiBundle\Mcp\SignIn\Entity\CredentialType;
use Cwa\ApiBundle\Mcp\SignIn\SignInUrls;
use Cwa\ApiBundle\RefreshToken\Storage\RefreshTokenStorageInterface;
use Cwa\ApiBundle\Repository\AuditLog\AuditLogEntryRepository;
use Cwa\ApiBundle\Repository\ChangeHistory\ChangeHistoryContributorRepository;
use Cwa\ApiBundle\Repository\ChangeHistory\ChangeHistoryEntryRepository;
use Cwa\ApiBundle\Repository\User\UserRepository;
use Cwa\ApiBundle\Security\AdminRoles;
use Cwa\ApiBundle\Security\AttemptLimiter;
use Cwa\ApiBundle\Security\ClientIpAddressResolver;
use Cwa\ApiBundle\Security\Http\AccountRequests;
use Cwa\ApiBundle\Security\PasswordAttemptLimiter;
use Cwa\ApiBundle\Security\UserChecker;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\RefreshToken;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\User;
use Cwa\ApiBundle\Tests\Helper\Doctrine\ServiceRepositoryFactory;
use Cwa\ApiBundle\Tests\Helper\TwoFactor\TwoFactorHarnessTrait;
use Cwa\ApiBundle\Tests\Helper\User\UserTargetEntity;
use Cwa\ApiBundle\Tests\Security\AttemptCounterDatabase;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Events;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Ramsey\Uuid\Doctrine\UuidType;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Role\RoleHierarchy;

trait PersonalDataHarnessTrait
{
    use TwoFactorHarnessTrait;

    private string $key;
    private string $password;

    private AuditLogEntryRepository $auditStore;
    private AuditLogWriter $auditWriter;
    private AuditLogReader $auditReader;
    private AuditLog $auditLog;
    private IriConverterInterface $iriConverter;

    private function setUpPersonalData(): void
    {
        $this->setUpTwoFactor();
        $this->key = bin2hex(random_bytes(16));
        $this->password = bin2hex(random_bytes(16));
        $hasher = $this->createStub(UserPasswordHasherInterface::class);
        $hasher->method('isPasswordValid')->willReturnCallback(fn (mixed $user, string $password): bool => $this->password === $password);
        $this->requests = new AccountRequests($this->tokenStorage, $this->entityManager, $hasher, new PasswordAttemptLimiter(new AttemptLimiter($this->attempts, $this->clock), AccountRequests::PASSWORD_KEY_PREFIX), User::class, $this->ssoProof);
        $this->entityManager->getConnection()->executeStatement('PRAGMA foreign_keys = ON');
        (new SchemaTool($this->entityManager))->createSchema(array_map($this->entityManager->getClassMetadata(...), [RefreshToken::class, AuditLogEntry::class, ChangeHistoryEntry::class, ChangeHistoryContributor::class, SsoIdentity::class, AssistantConnection::class, AssistantCredential::class, AssistantAllowedHost::class]));
        $this->iriConverter = $this->createStub(IriConverterInterface::class);
        $this->iriConverter->method('getIriFromResource')->willReturnCallback(static fn (object|string $resource, int $referenceType = 1, mixed $operation = null, array $context = []): string => '/users/' . ($resource instanceof AbstractUser ? (string) $resource->getId() : $context['uri_variables']['id']));
        $this->auditStore = new AuditLogEntryRepository(AttemptCounterDatabase::registry($this->entityManager));
        $this->auditWriter = new AuditLogWriter($this->auditStore, $this->clock);
        $this->auditReader = new AuditLogReader($this->auditStore, $this->iriConverter, User::class);
        $this->auditLog = new AuditLog($this->auditWriter, $this->tokenStorage, $this->requestStack, new ClientIpAddressResolver(), $this->iriConverter, $this->key);
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private static function entityManager(array $parameters): EntityManager
    {
        if (!Type::hasType('uuid')) {
            Type::addType('uuid', UuidType::class);
        }
        $configuration = ORMSetup::createAttributeMetadataConfig([
            __DIR__ . '/../../../src/Entity/Core',
            __DIR__ . '/../../../src/Entity/Component',
            __DIR__ . '/../../../src/Entity/User',
            __DIR__ . '/../../../src/Entity/Utility',
            __DIR__ . '/../../../src/Entity/Report',
            __DIR__ . '/../../../src/Entity/TwoFactor',
            __DIR__ . '/../../../src/Entity/Security',
            __DIR__ . '/../../../src/Entity/AuditLog',
            __DIR__ . '/../../../src/ChangeHistory/Entity',
            __DIR__ . '/../../../src/Entity/Sso',
            __DIR__ . '/../../../src/Mcp/SignIn/Entity',
            __DIR__ . '/../../Functional/TestBundle/Entity',
        ], true);
        $configuration->setRepositoryFactory(new ServiceRepositoryFactory());
        $configuration->enableNativeLazyObjects(true);
        $configuration->setRepositoryFactory(new \Cwa\ApiBundle\Tests\Doctrine\Repository\ServiceRepositoryFactory());
        $entityManager = new EntityManager(DriverManager::getConnection($parameters, $configuration), $configuration);
        $events = $entityManager->getEventManager();
        $events->addEventListener(Events::loadClassMetadata, new TablePrefixExtension('_acb_'));
        $events->addEventListener(Events::loadClassMetadata, new MappedSuperclassDiscriminatorMapListener());
        $events->addEventSubscriber(UserTargetEntity::listener());

        return $entityManager;
    }

    private function export(int $limit = PersonalDataExport::LIMIT, bool $changeHistoryEnabled = true, bool $refreshTokens = true, bool $assistants = true): PersonalDataExport
    {
        $allowedHosts = new AllowedHosts($this->entityManager, ['claude.ai']);
        $connections = new Connections($this->entityManager, $this->clock, $allowedHosts, new UserChecker(), new RoleHierarchy(AdminRoles::HIERARCHY), new SignInUrls($this->createStub(UrlGeneratorInterface::class), 'https://api.example.com', 'https://www.example.com', '/_cwa/connect'));

        return new PersonalDataExport(
            $this->entityManager,
            $this->iriConverter,
            $this->auditReader,
            new RoleHierarchy(AdminRoles::HIERARCHY),
            new IdleTimeout(new RoleHierarchy(AdminRoles::HIERARCHY)),
            $refreshTokens ? RefreshToken::class : null,
            $changeHistoryEnabled ? new ChangeHistoryEntryRepository(AttemptCounterDatabase::registry($this->entityManager)) : null,
            $changeHistoryEnabled ? new ChangeHistoryContributorRepository(AttemptCounterDatabase::registry($this->entityManager)) : null,
            $assistants ? $connections : null,
            $assistants ? $allowedHosts : null,
            $limit,
        );
    }

    private function userWithEverything(): User
    {
        [$user] = $this->enrolledUser();
        $user->setAdminPreferences(['theme' => 'dark'])
            ->setIdleTimeoutMinutes(20)
            ->setNewEmailAddress('new@example.com')
            ->setEmailAddressVerified(false)
            ->setPasswordRequestedAt(new \DateTime('2026-01-04 03:04:05', new \DateTimeZone('UTC')))
            ->setTwoFactorLastTotpStep(123456)
            ->setTwoFactorSetupSkippedAt(new \DateTimeImmutable('2026-10-05 06:07:08', new \DateTimeZone('Europe/London')))
            ->setModifiedAt(new \DateTime('2026-01-03 03:04:05', new \DateTimeZone('UTC')));
        $passkey = new TwoFactorPasskey($user, 'Laptop', 'credential-id', 'public-key', 'user-handle', '00000000-0000-0000-0000-000000000000', ['internal'], 7, true, false, true, new \DateTimeImmutable('2026-10-01', new \DateTimeZone('UTC')));
        $passkey->lastUsedAt = new \DateTimeImmutable('2026-10-02', new \DateTimeZone('UTC'));
        $passkey->lastChallengeAt = 1790000000;
        $this->entityManager->persist($passkey);
        $this->entityManager->persist(new SsoIdentity($user, 'google', 'google-subject', 'user@example.com', new \DateTimeImmutable('2026-09-01', new \DateTimeZone('UTC'))));
        $connection = new AssistantConnection($user, 'Claude', 'claude.ai', 'claude.ai', 'https://claude.ai/callback', 'https://api.example.com/_api/mcp', new \DateTimeImmutable('2026-08-01', new \DateTimeZone('UTC')));
        $this->entityManager->persist($connection);
        $this->entityManager->persist(new AssistantCredential(bin2hex(random_bytes(16)), CredentialType::Refresh, $connection, $this->clock->now()->modify('+1 day')));
        $this->entityManager->persist(new AssistantAllowedHost($user, 'example.ai'));
        $this->entityManager->flush();
        $this->persistRefreshToken($user, '2026-11-01 00:00:00 UTC', '2026-11-01 01:00:00 UTC');
        $this->persistRefreshToken($user, '2026-11-02 00:00:00 UTC', '2100-01-01 00:00:00 UTC', '2026-11-02 00:10:00 UTC');
        $this->persistContribution($user, $this->persistChange($user, '/page/1', 1));
        $this->persistChange($user, '/page/2', 2, 'Claude');
        $this->writeAudit(AuditLog::SIGN_IN, $user, $user, '192.0.2.1', AuditLog::FAILURE, 'fingerprint');

        return $user;
    }

    private function erasure(bool $changeHistoryEnabled = true, ?string $secret = null): UserErasure
    {
        return new UserErasure($this->auditStore, $this->auditLog, $this->iriConverter, User::class, $secret ?? $this->key, $changeHistoryEnabled ? new ChangeHistoryEntryRepository(AttemptCounterDatabase::registry($this->entityManager)) : null, $changeHistoryEnabled ? new ChangeHistoryContributorRepository(AttemptCounterDatabase::registry($this->entityManager)) : null);
    }

    private function listenForDeletions(bool $changeHistoryEnabled = true): void
    {
        $listener = new UserDeletionListener($this->erasure($changeHistoryEnabled), $this->auditLog);
        $this->entityManager->getEventManager()->addEventListener([Events::onFlush, Events::postFlush], $listener);
    }

    private function deleter(): UserDeleter
    {
        $storage = $this->createStub(RefreshTokenStorageInterface::class);
        $storage->method('expireAll')->willReturnCallback(function (AbstractUser $user): void {
            $this->expiredSessions[] = $user->getUsername();
        });

        return new UserDeleter($this->entityManager, new ActiveSuperAdmins(new UserRepository(AttemptCounterDatabase::registry($this->entityManager), User::class, 3600, 3600), new RoleHierarchy(AdminRoles::HIERARCHY)), new SignOutEverywhere($storage, $this->store, $this->auditLog));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function auditRows(): array
    {
        [$connection, $table, $columns] = $this->auditStore->table();

        return array_map(static function (array $row) use ($columns): array {
            $named = [];
            foreach ($columns as $field => $column) {
                $named[$field] = $row[$column];
            }

            return $named;
        }, $connection->fetchAllAssociative(\sprintf('SELECT * FROM %s ORDER BY %s', $table, $columns['sequence'])));
    }

    private function writeAudit(string $event, ?AbstractUser $actor, ?AbstractUser $target, string $clientAddress, string $outcome = AuditLog::SUCCESS, ?string $fingerprint = null): void
    {
        $this->auditWriter->write(new AuditLogRecord(
            $event,
            $outcome,
            actorId: null === $actor ? null : strtolower((string) $actor->getId()),
            actorUsername: $actor?->getUsername(),
            assistantId: null === $actor ? null : 'assistant-of-' . $actor->getUsername(),
            assistantName: null === $actor ? null : 'Assistant of ' . $actor->getUsername(),
            targetIri: null === $target ? null : '/users/' . $target->getId(),
            targetType: null === $target ? null : 'User',
            clientAddress: $clientAddress,
            userAgent: 'Agent ' . $clientAddress,
            attemptFingerprint: $fingerprint,
            targetLabel: $target?->getUsername(),
            source: null === $actor ? AuditLog::SOURCE_ANONYMOUS : AuditLog::SOURCE_USER,
        ));
    }

    private function persistRefreshToken(AbstractUser $user, string $createdAt, string $expiresAt, ?string $lastActivityAt = null): void
    {
        $token = new RefreshToken();
        $token->setUser($user);
        $token->setCreatedAt(new \DateTimeImmutable($createdAt));
        $token->setExpiresAt(new \DateTimeImmutable($expiresAt));
        $token->setLastActivityAt(null === $lastActivityAt ? null : new \DateTimeImmutable($lastActivityAt));
        $this->entityManager->persist($token);
        $this->entityManager->flush();
    }

    private function persistChange(AbstractUser $user, string $resourceIri, int $sequence, ?string $agentName = null): ChangeHistoryEntry
    {
        $entry = new ChangeHistoryEntry();
        $entry->user = $user;
        $entry->username = $user->getUsername();
        $entry->resourceIri = $resourceIri;
        $entry->resourceClass = 'App\\Entity\\Page';
        $entry->kind = 'updated';
        $entry->label = 'Label ' . $sequence;
        $entry->agentId = null === $agentName ? null : 'agent-' . $sequence;
        $entry->agentName = $agentName;
        $entry->before = ['secret-before' => $sequence];
        $entry->after = ['secret-after' => $sequence];
        $entry->changeCount = $sequence;
        $entry->sequence = $sequence;
        $entry->createdAt = new \DateTimeImmutable('2026-11-0' . $sequence . ' 10:00:00', new \DateTimeZone('UTC'));
        $entry->modifiedAt = new \DateTimeImmutable('2026-11-0' . $sequence . ' 11:00:00', new \DateTimeZone('UTC'));
        $this->entityManager->persist($entry);
        $this->entityManager->flush();

        return $entry;
    }

    private function persistContribution(AbstractUser $user, ChangeHistoryEntry $entry): ChangeHistoryContributor
    {
        $contribution = new ChangeHistoryContributor();
        $contribution->entry = $entry;
        $contribution->user = $user;
        $contribution->username = $user->getUsername();
        $this->entityManager->persist($contribution);
        $this->entityManager->flush();

        return $contribution;
    }
}
