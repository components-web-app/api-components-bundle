<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Security;

use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Events;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\AbstractManagerRegistry;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\Proxy;
use Silverback\ApiComponentsBundle\Doctrine\Extension\ORM\TablePrefixExtension;
use Silverback\ApiComponentsBundle\Repository\Security\AttemptCountRepository;
use Silverback\ApiComponentsBundle\Security\AttemptCounter;
use Silverback\ApiComponentsBundle\Security\AttemptLimiter;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Doctrine\QueryCountingMiddleware;
use Symfony\Component\Clock\NativeClock;

final class AttemptCounterDatabase
{
    /**
     * @param array<string, mixed> $connectionParameters
     */
    public static function entityManager(array $connectionParameters, Middleware ...$middlewares): EntityManager
    {
        $configuration = ORMSetup::createAttributeMetadataConfig([__DIR__ . '/../../src/Entity/Security'], true);
        $configuration->enableNativeLazyObjects(true);
        $configuration->setMiddlewares([new QueryCountingMiddleware(), ...$middlewares]);
        $configuration->setRepositoryFactory(new \Silverback\ApiComponentsBundle\Tests\Doctrine\Repository\ServiceRepositoryFactory());
        $entityManager = new EntityManager(DriverManager::getConnection($connectionParameters, $configuration), $configuration);
        $entityManager->getEventManager()->addEventListener(Events::loadClassMetadata, new TablePrefixExtension('_acb_'));

        return $entityManager;
    }

    public static function recreateSchema(EntityManager $entityManager, bool $isMemory): void
    {
        $schemaTool = new SchemaTool($entityManager);
        if (!$isMemory) {
            $schemaTool->dropDatabase();
        }
        $schemaTool->createSchema($entityManager->getMetadataFactory()->getAllMetadata());
    }

    public static function inMemoryCounter(): AttemptCounter
    {
        $entityManager = self::entityManager(['driver' => 'pdo_sqlite', 'memory' => true]);
        self::recreateSchema($entityManager, true);

        return new AttemptCounter(self::store($entityManager), new NativeClock());
    }

    public static function inMemoryLimiter(): AttemptLimiter
    {
        return new AttemptLimiter(self::inMemoryCounter(), new NativeClock());
    }

    public static function store(EntityManager $entityManager): AttemptCountRepository
    {
        return new AttemptCountRepository(self::registry($entityManager));
    }

    public static function registry(EntityManager $entityManager): ManagerRegistry
    {
        return new class($entityManager) extends AbstractManagerRegistry {
            public function __construct(private readonly EntityManager $entityManager)
            {
                parent::__construct('test', ['default' => 'connection'], ['default' => 'manager'], 'default', 'default', Proxy::class);
            }

            protected function getService(string $name): object
            {
                return 'connection' === $name ? $this->entityManager->getConnection() : $this->entityManager;
            }

            protected function resetService(string $name): void
            {
            }
        };
    }
}
