<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Helper\Doctrine;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepositoryInterface;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Repository\DefaultRepositoryFactory;
use Doctrine\ORM\Repository\RepositoryFactory;
use Doctrine\Persistence\AbstractManagerRegistry;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\Proxy;

final class ServiceRepositoryFactory implements RepositoryFactory
{
    /** @var array<string, EntityRepository<object>> */
    private array $repositories = [];

    private readonly DefaultRepositoryFactory $default;

    public function __construct()
    {
        $this->default = new DefaultRepositoryFactory();
    }

    public function getRepository(EntityManagerInterface $entityManager, string $entityName): EntityRepository
    {
        $repositoryClass = $entityManager->getClassMetadata($entityName)->customRepositoryClassName;
        if (null === $repositoryClass || !is_a($repositoryClass, ServiceEntityRepositoryInterface::class, true)) {
            return $this->default->getRepository($entityManager, $entityName);
        }

        $key = spl_object_id($entityManager) . $repositoryClass;

        return $this->repositories[$key] ??= new $repositoryClass(self::registry($entityManager));
    }

    public static function registry(EntityManagerInterface $entityManager): ManagerRegistry
    {
        return new class($entityManager) extends AbstractManagerRegistry {
            public function __construct(private readonly EntityManagerInterface $entityManager)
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
