<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Helper\Session;

use ApiPlatform\Metadata\IriConverterInterface;
use Cwa\ApiBundle\Doctrine\Extension\ORM\TablePrefixExtension;
use Cwa\ApiBundle\Entity\AuditLog\AuditLogEntry;
use Cwa\ApiBundle\Entity\Core\SiteConfigParameter;
use Cwa\ApiBundle\Entity\User\AbstractUser;
use Cwa\ApiBundle\EventListener\Doctrine\MappedSuperclassDiscriminatorMapListener;
use Cwa\ApiBundle\Helper\AuditLog\AuditLog;
use Cwa\ApiBundle\Helper\AuditLog\AuditLogWriter;
use Cwa\ApiBundle\Mcp\SignIn\Entity\AssistantAllowedHost;
use Cwa\ApiBundle\Mcp\SignIn\Entity\AssistantAuthorizationRequest;
use Cwa\ApiBundle\Mcp\SignIn\Entity\AssistantConnection;
use Cwa\ApiBundle\Mcp\SignIn\Entity\AssistantCredential;
use Cwa\ApiBundle\Repository\AuditLog\AuditLogEntryRepository;
use Cwa\ApiBundle\Security\ClientIpAddressResolver;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\RefreshToken;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\User;
use Cwa\ApiBundle\Tests\Helper\Doctrine\ServiceRepositoryFactory;
use Cwa\ApiBundle\Tests\Helper\User\UserTargetEntity;
use Cwa\ApiBundle\Tests\Security\AttemptCounterDatabase;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Events;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Ramsey\Uuid\Doctrine\UuidType;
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
        $configuration->setRepositoryFactory(new \Cwa\ApiBundle\Tests\Doctrine\Repository\ServiceRepositoryFactory());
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
