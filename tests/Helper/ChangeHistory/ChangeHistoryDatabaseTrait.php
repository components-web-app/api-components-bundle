<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Helper\ChangeHistory;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\IriConverterInterface;
use ApiPlatform\Metadata\Property\Factory\PropertyMetadataFactoryInterface;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\ResourceMetadataCollection;
use Cwa\ApiBundle\AttributeReader\PublishableAttributeReader;
use Cwa\ApiBundle\AttributeReader\TimestampedAttributeReader;
use Cwa\ApiBundle\AttributeReader\UploadableAttributeReader;
use Cwa\ApiBundle\Doctrine\Extension\ORM\TablePrefixExtension;
use Cwa\ApiBundle\EventListener\Doctrine\MappedSuperclassDiscriminatorMapListener;
use Cwa\ApiBundle\EventListener\Doctrine\PublishableListener;
use Cwa\ApiBundle\EventListener\Doctrine\TimestampedListener;
use Cwa\ApiBundle\EventListener\Doctrine\UploadableListener;
use Cwa\ApiBundle\Helper\ChangeHistory\ChangeHistoryWriter;
use Cwa\ApiBundle\Helper\ChangeHistory\FieldAccess;
use Cwa\ApiBundle\Helper\ChangeHistory\RecordedFields;
use Cwa\ApiBundle\Helper\ChangeHistory\Snapshots;
use Cwa\ApiBundle\Helper\Publishable\PublishableStatusChecker;
use Cwa\ApiBundle\Helper\Uploadable\UploadableFileManager;
use Cwa\ApiBundle\Repository\ChangeHistory\ChangeHistoryContributorRepository;
use Cwa\ApiBundle\Repository\ChangeHistory\ChangeHistoryEntryRepository;
use Cwa\ApiBundle\Security\AdminRoles;
use Cwa\ApiBundle\Serializer\MappingLoader\CwaResourceLoader;
use Cwa\ApiBundle\Tests\Doctrine\Extension\ORM\RouteDatabaseTrait;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Doctrine\QueryCountingMiddleware;
use Cwa\ApiBundle\Tests\Helper\Doctrine\ServiceRepositoryFactory;
use Cwa\ApiBundle\Tests\Helper\User\UserTargetEntity;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Events;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use Ramsey\Uuid\Doctrine\UuidType;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Role\RoleHierarchy;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\Mapping\Loader\LoaderChain;

trait ChangeHistoryDatabaseTrait
{
    use RouteDatabaseTrait;

    private EntityManager $entityManager;
    private ManagerRegistry $registry;
    private MockClock $clock;
    private PublishableAttributeReader $publishableAttributeReader;

    /** @var list<array{object, string}> */
    private array $writtenUploadFields = [];

    private function setUpChangeHistoryDatabase(): void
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
            __DIR__ . '/../../../src/ChangeHistory/Entity',
            __DIR__ . '/../../Functional/TestBundle/Entity',
        ], true);
        $configuration->setRepositoryFactory(new ServiceRepositoryFactory());
        $configuration->enableNativeLazyObjects(true);
        $configuration->setMiddlewares([new QueryCountingMiddleware()]);
        QueryCountingMiddleware::reset();
        $connectionParameters = self::connectionParameters();
        $this->entityManager = new EntityManager(DriverManager::getConnection($connectionParameters, $configuration), $configuration);
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($this->entityManager);
        $registry->method('getManagers')->willReturn(['default' => $this->entityManager]);
        $registry->method('getRepository')->willReturnCallback(fn (string $class): object => $this->entityManager->getRepository($class));
        $this->registry = $registry;
        $this->publishableAttributeReader = new PublishableAttributeReader($registry);

        $events = $this->entityManager->getEventManager();
        $events->addEventListener(Events::loadClassMetadata, new TablePrefixExtension('_acb_'));
        $events->addEventListener(Events::loadClassMetadata, new MappedSuperclassDiscriminatorMapListener());
        $events->addEventListener(Events::loadClassMetadata, new PublishableListener($this->publishableAttributeReader));
        $events->addEventListener(Events::loadClassMetadata, new UploadableListener(new UploadableAttributeReader($registry, true)));
        $events->addEventListener(Events::loadClassMetadata, new TimestampedListener(new TimestampedAttributeReader($registry)));
        $events->addEventSubscriber(UserTargetEntity::listener());
        $schemaTool = new SchemaTool($this->entityManager);
        $allMetadata = $this->entityManager->getMetadataFactory()->getAllMetadata();
        if (!($connectionParameters['memory'] ?? false)) {
            $schemaTool->dropDatabase();
        }
        $schemaTool->createSchema($allMetadata);
        $this->clock = new MockClock('2026-12-01 12:00:00');
    }

    private function repository(): ChangeHistoryEntryRepository
    {
        return new ChangeHistoryEntryRepository($this->registry);
    }

    private function contributorRepository(): ChangeHistoryContributorRepository
    {
        return new ChangeHistoryContributorRepository($this->registry);
    }

    private function uploadableFileManager(): UploadableFileManager
    {
        $manager = $this->createStub(UploadableFileManager::class);
        $manager->method('isFieldWritten')->willReturnCallback(fn (object $object, string $field): bool => \in_array([$object, $field], $this->writtenUploadFields, true));

        return $manager;
    }

    private function writer(): ChangeHistoryWriter
    {
        return new ChangeHistoryWriter($this->repository(), $this->contributorRepository(), $this->clock);
    }

    /**
     * @param list<ApiResource>                                                                $resourceMetadata
     * @param array<string, string|array{security?: string, securityPostDenormalize?: string}> $securedProperties
     */
    private function recordedFields(array $resourceMetadata = [], array $securedProperties = []): RecordedFields
    {
        $resources = $this->createStub(ResourceMetadataCollectionFactoryInterface::class);
        $resources->method('create')->willReturnCallback(static fn (string $class): ResourceMetadataCollection => new ResourceMetadataCollection($class, $resourceMetadata));
        $properties = $this->createStub(PropertyMetadataFactoryInterface::class);
        $properties->method('create')->willReturnCallback(static function (string $class, string $property) use ($securedProperties): ApiProperty {
            $secured = $securedProperties[$property] ?? [];
            if (\is_string($secured)) {
                $secured = [$secured => "is_granted('ROLE_SUPER_ADMIN')"];
            }

            return new ApiProperty(security: $secured['security'] ?? null, securityPostDenormalize: $secured['securityPostDenormalize'] ?? null);
        });

        return new RecordedFields(
            $this->registry,
            new ClassMetadataFactory(new LoaderChain([new AttributeLoader(), new CwaResourceLoader()])),
            $resources,
            $properties,
            new RoleHierarchy(AdminRoles::HIERARCHY),
            $this->publishableAttributeReader,
            new UploadableAttributeReader($this->registry, true),
            new TimestampedAttributeReader($this->registry),
        );
    }

    /**
     * @param array<string, string|array{security?: string, securityPostDenormalize?: string}> $securedProperties
     * @param list<string>                                                                     $grantedRoles
     */
    private function fieldAccess(array $securedProperties = [], array $grantedRoles = []): FieldAccess
    {
        $authorizationChecker = $this->createStub(AuthorizationCheckerInterface::class);
        $authorizationChecker->method('isGranted')->willReturnCallback(static fn (mixed $attribute): bool => $attribute instanceof Expression && 1 === preg_match("/\\Ais_granted\\('([A-Z_]+)'\\)\\z/", (string) $attribute, $match) && \in_array($match[1], $grantedRoles, true));

        return new FieldAccess($this->recordedFields([], $securedProperties), $authorizationChecker);
    }

    /**
     * @param list<string> $roles
     */
    private function statusChecker(array $roles = ['ROLE_CMS_ADMIN', 'ROLE_USER']): PublishableStatusChecker
    {
        $authorizationChecker = $this->createStub(AuthorizationCheckerInterface::class);
        $authorizationChecker->method('isGranted')->willReturnCallback(static fn (mixed $attribute): bool => 1 === preg_match("/is_granted\\('([A-Z_]+)'\\)/", (string) $attribute, $match) && \in_array($match[1], $roles, true));

        return new PublishableStatusChecker($this->registry, $this->publishableAttributeReader, $authorizationChecker, "is_granted('ROLE_CMS_ADMIN')");
    }

    private function snapshots(): Snapshots
    {
        return new Snapshots($this->registry, $this->iriConverter(), $this->recordedFields());
    }

    private function iriConverter(): IriConverterInterface
    {
        $iriConverter = $this->createStub(IriConverterInterface::class);
        $iriConverter->method('getIriFromResource')->willReturnCallback(static fn (object|string $resource): string => \is_object($resource) && method_exists($resource, 'getId') ? '/' . strtolower(new \ReflectionClass($resource)->getShortName()) . '/' . $resource->getId() : '/.well-known/genid/1');

        return $iriConverter;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(): array
    {
        [$connection, $table, $columns] = $this->repository()->table();

        $rows = $connection->fetchAllAssociative(\sprintf('SELECT * FROM %s ORDER BY %s, %s', $table, $columns['sequence'], $columns['id']));

        return array_map(static function (array $row) use ($columns): array {
            foreach ([$columns['before'], $columns['after']] as $column) {
                $row[$column] = null === $row[$column] ? null : json_encode(json_decode((string) $row[$column], false, 512, \JSON_THROW_ON_ERROR), \JSON_THROW_ON_ERROR);
            }

            return $row;
        }, $rows);
    }

    /**
     * @return list<string>
     */
    private function writeInOneMicrosecondWithIdsInReverse(): array
    {
        [$connection, $table, $columns] = $this->repository()->table();
        $written = array_map(strval(...), $connection->fetchFirstColumn(\sprintf('SELECT %s FROM %s ORDER BY %s', $columns['id'], $table, $columns['sequence'])));
        $ids = [];
        foreach ($written as $index => $id) {
            $ids[] = $tied = \sprintf('00000000-0000-4000-8000-%012d', \count($written) - $index);
            $connection->update($table, [$columns['id'] => $tied, $columns['sequence'] => 1], [$columns['id'] => $id]);
        }

        return $ids;
    }
}
