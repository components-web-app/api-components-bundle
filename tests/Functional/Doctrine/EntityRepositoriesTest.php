<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Functional\Doctrine;

use Cwa\ApiBundle\Entity\Core\AbstractPageData;
use Cwa\ApiBundle\Entity\Core\ComponentGroup;
use Cwa\ApiBundle\Entity\Core\ComponentPosition;
use Cwa\ApiBundle\Entity\Core\Layout;
use Cwa\ApiBundle\Entity\Core\Page;
use Cwa\ApiBundle\Entity\Core\Route;
use Cwa\ApiBundle\Repository\Core\ComponentGroupRepository;
use Cwa\ApiBundle\Repository\Core\ComponentPositionRepository;
use Cwa\ApiBundle\Repository\Core\LayoutRepository;
use Cwa\ApiBundle\Repository\Core\PageRepository;
use Cwa\ApiBundle\Repository\Core\RouteRepository;
use Cwa\ApiBundle\Tests\Functional\FunctionalTestCase;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\PageData;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\Attributes\DataProvider;

final class EntityRepositoriesTest extends FunctionalTestCase
{
    /**
     * @return iterable<string, array{class-string, class-string}>
     */
    public static function entitiesAndTheirRepositories(): iterable
    {
        yield 'a page' => [Page::class, PageRepository::class];
        yield 'a layout' => [Layout::class, LayoutRepository::class];
        yield 'a component group' => [ComponentGroup::class, ComponentGroupRepository::class];
        yield 'a component position' => [ComponentPosition::class, ComponentPositionRepository::class];
        yield 'a route' => [Route::class, RouteRepository::class];
    }

    /**
     * @param class-string $entityClass
     * @param class-string $repositoryClass
     */
    #[DataProvider('entitiesAndTheirRepositories')]
    public function test_the_entity_manager_returns_the_bundle_repository_service(string $entityClass, string $repositoryClass): void
    {
        static::bootKernel();

        $repository = static::getEntityManager()->getRepository($entityClass);

        self::assertSame([$repositoryClass, $entityClass], [$repository::class, $repository->getClassName()]);
        self::assertSame($repository, static::getContainer()->get($repositoryClass));
    }

    public function test_a_page_data_class_gets_a_repository_of_its_own_class(): void
    {
        static::bootKernel();

        $repository = static::getEntityManager()->getRepository(PageData::class);

        self::assertSame([EntityRepository::class, PageData::class], [$repository::class, $repository->getClassName()]);
        self::assertNull(static::getEntityManager()->getClassMetadata(AbstractPageData::class)->customRepositoryClassName);
    }
}
