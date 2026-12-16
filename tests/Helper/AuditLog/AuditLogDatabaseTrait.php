<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Helper\AuditLog;

use ApiPlatform\Metadata\Exception\InvalidArgumentException;
use ApiPlatform\Metadata\IriConverterInterface;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware as LoggingMiddleware;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Events;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\AbstractLogger;
use Ramsey\Uuid\Uuid;
use Silverback\ApiComponentsBundle\Doctrine\Extension\ORM\TablePrefixExtension;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLogReader;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLogRecord;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLogWriter;
use Silverback\ApiComponentsBundle\Repository\AuditLog\AuditLogEntryRepository;
use Silverback\ApiComponentsBundle\Tests\Doctrine\Extension\ORM\RouteDatabaseTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\Tests\Security\AttemptCounterDatabase;
use Symfony\Component\Clock\MockClock;

trait AuditLogDatabaseTrait
{
    use RouteDatabaseTrait;

    private EntityManager $entityManager;
    private ManagerRegistry $registry;
    private MockClock $clock;
    /** @var list<string> */
    private array $statements = [];

    private function setUpAuditLogDatabase(): void
    {
        $configuration = ORMSetup::createAttributeMetadataConfig([__DIR__ . '/../../../src/Entity/AuditLog'], true);
        $configuration->enableNativeLazyObjects(true);
        $statements = &$this->statements;
        $configuration->setMiddlewares([new LoggingMiddleware(new class($statements) extends AbstractLogger {
            /** @param list<string> $statements */
            public function __construct(private array &$statements)
            {
            }

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->statements[] = \is_string($context['sql'] ?? null) ? $context['sql'] : (string) $message;
            }
        })]);
        $connectionParameters = self::connectionParameters();
        $this->entityManager = new EntityManager(DriverManager::getConnection($connectionParameters, $configuration), $configuration);
        $this->entityManager->getEventManager()->addEventListener(Events::loadClassMetadata, new TablePrefixExtension('_acb_'));
        $schemaTool = new SchemaTool($this->entityManager);
        if (!($connectionParameters['memory'] ?? false)) {
            $schemaTool->dropDatabase();
        }
        $schemaTool->createSchema($this->entityManager->getMetadataFactory()->getAllMetadata());
        $this->registry = AttemptCounterDatabase::registry($this->entityManager);
        $this->clock = new MockClock('2026-12-01 12:00:00');
    }

    private function store(): AuditLogEntryRepository
    {
        return new AuditLogEntryRepository($this->registry);
    }

    private function writer(): AuditLogWriter
    {
        return new AuditLogWriter($this->store(), $this->clock);
    }

    private function reader(): AuditLogReader
    {
        $iriConverter = $this->createStub(IriConverterInterface::class);
        $iriConverter->method('getIriFromResource')->willReturnCallback(static fn (object|string $resource, int $referenceType = 1, mixed $operation = null, array $context = []): string => User::class === $resource ? '/users/' . $context['uri_variables']['id'] : '/.well-known/genid/1');
        $iriConverter->method('getResourceFromIri')->willReturnCallback(static function (string $iri): object {
            if (1 !== preg_match('#\\A/users/([0-9a-f-]{36})\\z#', $iri, $match)) {
                throw new InvalidArgumentException('Not a user.');
            }
            $user = new User();
            new \ReflectionProperty(User::class, 'id')->setValue($user, Uuid::fromString($match[1]));

            return $user;
        });

        return new AuditLogReader($this->store(), $iriConverter, User::class);
    }

    private function write(string $event, ?string $actorId = null, ?string $targetIri = null, string $outcome = 'success'): void
    {
        $this->writer()->write(new AuditLogRecord($event, $outcome, actorId: $actorId, actorUsername: null === $actorId ? null : 'user-' . substr($actorId, 0, 4), targetIri: $targetIri, targetType: null === $targetIri ? null : 'User', clientAddress: '2001:db8::1'));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(): array
    {
        [$connection, $table, $columns] = $this->store()->table();

        return $connection->fetchAllAssociative(\sprintf('SELECT * FROM %s ORDER BY %s', $table, $columns['sequence']));
    }
}
