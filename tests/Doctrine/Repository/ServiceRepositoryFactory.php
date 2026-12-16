<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Doctrine\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepositoryInterface;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Repository\RepositoryFactory;
use Doctrine\Persistence\ObjectRepository;
use Silverback\ApiComponentsBundle\Tests\Security\AttemptCounterDatabase;

final class ServiceRepositoryFactory implements RepositoryFactory
{
    /**
     * @var array<string, ObjectRepository<object>>
     */
    private array $repositories = [];

    public function getRepository(EntityManagerInterface $entityManager, string $entityName): EntityRepository
    {
        $metadata = $entityManager->getClassMetadata($entityName);
        $key = spl_object_id($entityManager) . $metadata->getName();
        if (!isset($this->repositories[$key])) {
            $class = $metadata->customRepositoryClassName ?? $entityManager->getConfiguration()->getDefaultRepositoryClassName();
            if (is_subclass_of($class, ServiceEntityRepositoryInterface::class)) {
                \assert($entityManager instanceof EntityManager);
                $this->repositories[$key] = new $class(AttemptCounterDatabase::registry($entityManager));
            } else {
                $this->repositories[$key] = new $class($entityManager, $metadata);
            }
        }
        $repository = $this->repositories[$key];
        \assert($repository instanceof EntityRepository);

        return $repository;
    }
}
