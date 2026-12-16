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
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Events;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Ramsey\Uuid\Doctrine\UuidType;
use Silverback\ApiComponentsBundle\Doctrine\Extension\ORM\TablePrefixExtension;
use Silverback\ApiComponentsBundle\Entity\AuditLog\AuditLogEntry;
use Silverback\ApiComponentsBundle\Entity\Core\SiteConfigParameter;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\EventListener\Doctrine\MappedSuperclassDiscriminatorMapListener;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLog;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLogWriter;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Entity\AssistantAllowedHost;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Entity\AssistantAuthorizationRequest;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Entity\AssistantConnection;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Entity\AssistantCredential;
use Silverback\ApiComponentsBundle\Repository\AuditLog\AuditLogEntryRepository;
use Silverback\ApiComponentsBundle\Security\ClientIpAddressResolver;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\RefreshToken;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\Tests\Helper\Doctrine\ServiceRepositoryFactory;
use Silverback\ApiComponentsBundle\Tests\Helper\User\UserTargetEntity;
use Silverback\ApiComponentsBundle\Tests\Security\AttemptCounterDatabase;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

final class SessionTestDatabase
{
    public static function entityManager(): EntityManager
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
            __DIR__ . '/../../../src/Entity/AuditLog',
            __DIR__ . '/../../../src/Mcp/SignIn/Entity',
            __DIR__ . '/../../Functional/TestBundle/Entity',
        ], true);
        $configuration->setRepositoryFactory(new ServiceRepositoryFactory());
        $configuration->enableNativeLazyObjects(true);
        $configuration->setRepositoryFactory(new \Silverback\ApiComponentsBundle\Tests\Doctrine\Repository\ServiceRepositoryFactory());
        $entityManager = new EntityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration), $configuration);
        $events = $entityManager->getEventManager();
        $events->addEventListener(Events::loadClassMetadata, new TablePrefixExtension('_acb_'));
        $events->addEventListener(Events::loadClassMetadata, new MappedSuperclassDiscriminatorMapListener());
        $events->addEventSubscriber(UserTargetEntity::listener());
        (new SchemaTool($entityManager))->createSchema(array_map($entityManager->getClassMetadata(...), [
            User::class,
            RefreshToken::class,
            AuditLogEntry::class,
            AssistantAuthorizationRequest::class,
            AssistantConnection::class,
            AssistantCredential::class,
            AssistantAllowedHost::class,
            SiteConfigParameter::class,
        ]));

        return $entityManager;
    }

    public static function auditLog(EntityManager $entityManager, TokenStorageInterface $tokenStorage, RequestStack $requestStack, ClockInterface $clock, IriConverterInterface $iriConverter): AuditLog
    {
        return new AuditLog(new AuditLogWriter(new AuditLogEntryRepository(AttemptCounterDatabase::registry($entityManager)), $clock), $tokenStorage, $requestStack, new ClientIpAddressResolver(), $iriConverter, bin2hex(random_bytes(16)));
    }

    public static function userIri(object $resource): string
    {
        return $resource instanceof AbstractUser ? '/users/' . $resource->getId() : '/.well-known/genid/1';
    }

    /**
     * @return list<array{event: string, outcome: string, reason: ?string, target_iri: ?string}>
     */
    public static function auditRows(EntityManager $entityManager): array
    {
        return array_map(static fn (array $row): array => ['event' => $row['event'], 'outcome' => $row['outcome'], 'reason' => $row['reason'], 'target_iri' => $row['target_iri']], $entityManager->getConnection()->fetchAllAssociative('SELECT event, outcome, reason, target_iri FROM _acb_audit_log_entry ORDER BY sequence'));
    }
}
