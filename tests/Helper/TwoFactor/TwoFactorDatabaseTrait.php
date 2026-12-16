<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Helper\TwoFactor;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Events;
use Doctrine\ORM\ORMSetup;
use Ramsey\Uuid\Doctrine\UuidType;
use Silverback\ApiComponentsBundle\Doctrine\Extension\ORM\TablePrefixExtension;
use Silverback\ApiComponentsBundle\EventListener\Doctrine\MappedSuperclassDiscriminatorMapListener;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\Tests\Helper\Doctrine\ServiceRepositoryFactory;
use Silverback\ApiComponentsBundle\Tests\Helper\User\UserTargetEntity;

trait TwoFactorDatabaseTrait
{
    private function persistUser(string $username = 'user'): User
    {
        $user = new User($username, $username . '@example.com', true, ['ROLE_USER'], 'hash');
        $user->setCreatedAt(new \DateTimeImmutable())->setModifiedAt(new \DateTime());
        $this->entityManager->persist($user);
        $this->entityManager->flush();

        return $user;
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
            __DIR__ . '/../../../src/Entity/Core',
            __DIR__ . '/../../../src/Entity/Component',
            __DIR__ . '/../../../src/Entity/User',
            __DIR__ . '/../../../src/Entity/Utility',
            __DIR__ . '/../../../src/Entity/Report',
            __DIR__ . '/../../../src/Entity/TwoFactor',
            __DIR__ . '/../../../src/Entity/Security',
            __DIR__ . '/../../Functional/TestBundle/Entity',
        ], true);
        $configuration->setRepositoryFactory(new ServiceRepositoryFactory());
        $configuration->enableNativeLazyObjects(true);
        $configuration->setRepositoryFactory(new \Silverback\ApiComponentsBundle\Tests\Doctrine\Repository\ServiceRepositoryFactory());
        $entityManager = new EntityManager(DriverManager::getConnection($parameters, $configuration), $configuration);
        $events = $entityManager->getEventManager();
        $events->addEventListener(Events::loadClassMetadata, new TablePrefixExtension('_acb_'));
        $events->addEventListener(Events::loadClassMetadata, new MappedSuperclassDiscriminatorMapListener());
        $events->addEventSubscriber(UserTargetEntity::listener());

        return $entityManager;
    }
}
