<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Sso;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Events;
use Doctrine\ORM\ORMSetup;
use Ramsey\Uuid\Doctrine\UuidType;
use Silverback\ApiComponentsBundle\Doctrine\Extension\ORM\TablePrefixExtension;
use Silverback\ApiComponentsBundle\EventListener\Doctrine\MappedSuperclassDiscriminatorMapListener;
use Silverback\ApiComponentsBundle\Sso\EventListener\UserAssociationListener;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\TwoFactor\EventListener\UserAssociationListener as TwoFactorUserAssociationListener;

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
            __DIR__ . '/../../src/Entity',
            __DIR__ . '/../../src/TwoFactor/Entity',
            __DIR__ . '/../../src/Security/Entity',
            __DIR__ . '/../../src/Sso/Entity',
            __DIR__ . '/../Functional/TestBundle/Entity',
        ], true);
        $configuration->enableNativeLazyObjects(true);
        $entityManager = new EntityManager(DriverManager::getConnection($parameters, $configuration), $configuration);
        $events = $entityManager->getEventManager();
        $events->addEventListener(Events::loadClassMetadata, new TablePrefixExtension($tablePrefix));
        $events->addEventListener(Events::loadClassMetadata, new MappedSuperclassDiscriminatorMapListener());
        $events->addEventListener(Events::loadClassMetadata, new TwoFactorUserAssociationListener(User::class));
        $events->addEventListener(Events::loadClassMetadata, new UserAssociationListener(User::class));

        return $entityManager;
    }
}
