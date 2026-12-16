<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Helper\Sso;

use Cwa\ApiBundle\Doctrine\Extension\ORM\TablePrefixExtension;
use Cwa\ApiBundle\EventListener\Doctrine\MappedSuperclassDiscriminatorMapListener;
use Cwa\ApiBundle\Tests\Helper\Doctrine\ServiceRepositoryFactory;
use Cwa\ApiBundle\Tests\Helper\User\UserTargetEntity;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Events;
use Doctrine\ORM\ORMSetup;
use Ramsey\Uuid\Doctrine\UuidType;

trait SsoDatabaseTrait
{
    /**
     * @param array<string, mixed> $parameters
     */
    private static function entityManager(array $parameters, string $tablePrefix = '_acb_'): EntityManager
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
            __DIR__ . '/../../../src/Entity/Sso',
            __DIR__ . '/../../Functional/TestBundle/Entity',
        ], true);
        $configuration->setRepositoryFactory(new ServiceRepositoryFactory());
        $configuration->enableNativeLazyObjects(true);
        $configuration->setRepositoryFactory(new \Cwa\ApiBundle\Tests\Doctrine\Repository\ServiceRepositoryFactory());
        $entityManager = new EntityManager(DriverManager::getConnection($parameters, $configuration), $configuration);
        $events = $entityManager->getEventManager();
        $events->addEventListener(Events::loadClassMetadata, new TablePrefixExtension($tablePrefix));
        $events->addEventListener(Events::loadClassMetadata, new MappedSuperclassDiscriminatorMapListener());
        $events->addEventSubscriber(UserTargetEntity::listener());

        return $entityManager;
    }
}
