<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Privacy;

use ApiPlatform\Metadata\IriConverterInterface;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Events;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Ramsey\Uuid\Doctrine\UuidType;
use Silverback\ApiComponentsBundle\AuditLog\AuditLog;
use Silverback\ApiComponentsBundle\AuditLog\AuditLogReader;
use Silverback\ApiComponentsBundle\AuditLog\AuditLogRecord;
use Silverback\ApiComponentsBundle\AuditLog\AuditLogWriter;
use Silverback\ApiComponentsBundle\AuditLog\Entity\AuditLogEntry;
use Silverback\ApiComponentsBundle\ChangeHistory\Entity\ChangeHistoryEntry;
use Silverback\ApiComponentsBundle\ChangeHistory\EventListener\UserAssociationListener as ChangeHistoryUserAssociationListener;
use Silverback\ApiComponentsBundle\Doctrine\Extension\ORM\TablePrefixExtension;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\EventListener\Doctrine\MappedSuperclassDiscriminatorMapListener;
use Silverback\ApiComponentsBundle\Mcp\SignIn\AllowedHosts;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Connections;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Entity\AssistantAllowedHost;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Entity\AssistantConnection;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Entity\AssistantCredential;
use Silverback\ApiComponentsBundle\Mcp\SignIn\EventListener\UserAssociationListener as SignInUserAssociationListener;
use Silverback\ApiComponentsBundle\Mcp\SignIn\SignInUrls;
use Silverback\ApiComponentsBundle\Privacy\PersonalDataExport;
use Silverback\ApiComponentsBundle\Security\AdminRoles;
use Silverback\ApiComponentsBundle\Security\ClientIpAddressResolver;
use Silverback\ApiComponentsBundle\Security\PasswordAttemptLimiter;
use Silverback\ApiComponentsBundle\Security\Session\IdleTimeout;
use Silverback\ApiComponentsBundle\Security\UserChecker;
use Silverback\ApiComponentsBundle\Sso\Entity\SsoIdentity;
use Silverback\ApiComponentsBundle\Sso\EventListener\UserAssociationListener as SsoUserAssociationListener;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\RefreshToken;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\Tests\Security\AttemptCounterDatabase;
use Silverback\ApiComponentsBundle\Tests\TwoFactor\TwoFactorHarnessTrait;
use Silverback\ApiComponentsBundle\TwoFactor\EventListener\UserAssociationListener as TwoFactorUserAssociationListener;
use Silverback\ApiComponentsBundle\TwoFactor\TwoFactorRequests;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Role\RoleHierarchy;

trait PersonalDataHarnessTrait
{
    use TwoFactorHarnessTrait;

    private string $key;
    private string $password;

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
        $this->requests = new TwoFactorRequests($this->tokenStorage, $this->entityManager, $hasher, new PasswordAttemptLimiter($this->attempts, TwoFactorRequests::PASSWORD_KEY_PREFIX), User::class, $this->ssoProof);
        (new SchemaTool($this->entityManager))->createSchema(array_map($this->entityManager->getClassMetadata(...), [RefreshToken::class, AuditLogEntry::class, ChangeHistoryEntry::class, SsoIdentity::class, AssistantConnection::class, AssistantCredential::class, AssistantAllowedHost::class]));
        $this->iriConverter = $this->createStub(IriConverterInterface::class);
        $this->iriConverter->method('getIriFromResource')->willReturnCallback(static fn (object|string $resource, int $referenceType = 1, mixed $operation = null, array $context = []): string => '/users/' . ($resource instanceof AbstractUser ? (string) $resource->getId() : $context['uri_variables']['id']));
        $this->auditWriter = new AuditLogWriter(AttemptCounterDatabase::registry($this->entityManager), $this->clock);
        $this->auditReader = new AuditLogReader($this->auditWriter, $this->iriConverter, User::class);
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
            __DIR__ . '/../../src/Entity',
            __DIR__ . '/../../src/TwoFactor/Entity',
            __DIR__ . '/../../src/Security/Entity',
            __DIR__ . '/../../src/AuditLog/Entity',
            __DIR__ . '/../../src/ChangeHistory/Entity',
            __DIR__ . '/../../src/Sso/Entity',
            __DIR__ . '/../../src/Mcp/SignIn/Entity',
            __DIR__ . '/../Functional/TestBundle/Entity',
        ], true);
        $configuration->enableNativeLazyObjects(true);
        $entityManager = new EntityManager(DriverManager::getConnection($parameters, $configuration), $configuration);
        $events = $entityManager->getEventManager();
        $events->addEventListener(Events::loadClassMetadata, new TablePrefixExtension('_acb_'));
        $events->addEventListener(Events::loadClassMetadata, new MappedSuperclassDiscriminatorMapListener());
        $events->addEventListener(Events::loadClassMetadata, new TwoFactorUserAssociationListener(User::class));
        $events->addEventListener(Events::loadClassMetadata, new ChangeHistoryUserAssociationListener(User::class));
        $events->addEventListener(Events::loadClassMetadata, new SsoUserAssociationListener(User::class));
        $events->addEventListener(Events::loadClassMetadata, new SignInUserAssociationListener(User::class));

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
            $changeHistoryEnabled,
            $assistants ? $connections : null,
            $assistants ? $allowedHosts : null,
            $limit,
        );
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
}
