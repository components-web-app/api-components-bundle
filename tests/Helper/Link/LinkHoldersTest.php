<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Helper\Link;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Mapping\ClassMetadataFactory;
use Silverback\ApiComponentsBundle\Entity\Core\Route;
use Silverback\ApiComponentsBundle\Entity\Utility\LinkInterface;
use Silverback\ApiComponentsBundle\Helper\Link\LinkHolders;
use Silverback\ApiComponentsBundle\Repository\Core\LinkHolderRepository;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyComponent;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyNavigationLink;
use Silverback\ApiComponentsBundle\Tests\Helper\OrphanedResource\OrphanedResourceDatabaseTestCase;

final class LinkHoldersTest extends OrphanedResourceDatabaseTestCase
{
    public function test_the_classes_declaring_a_link_are_the_entities_whose_own_route_association_comes_from_the_link_interface(): void
    {
        self::assertSame([DummyNavigationLink::class], (new LinkHolders(new LinkHolderRepository()))->linkClasses($this->entityManager));
    }

    public function test_every_link_to_the_routes_is_found_in_one_query_per_link_class_and_nothing_else(): void
    {
        $about = $this->route('/about');
        $contact = $this->route('/contact');
        $toAbout = [$this->link($about), $this->link($about)];
        $toContact = $this->link($contact);
        $this->link($this->route('/other'));
        $this->link(null);
        $this->persist(new DummyComponent());
        $this->entityManager->flush();
        $ids = [(string) $about->getId(), (string) $contact->getId(), (string) $about->getId()];
        $this->entityManager->clear();
        $this->queryLogger->queries = [];

        $found = (new LinkHolders(new LinkHolderRepository()))->findLinkingTo($this->entityManager, $ids);

        self::assertCount(1, $this->queryLogger->queries);
        self::assertEqualsCanonicalizing(
            array_map(static fn (DummyNavigationLink $link): string => (string) $link->getId(), [...$toAbout, $toContact]),
            array_map(static fn (LinkInterface $link): string => (string) $link->getId(), $found),
        );
        self::assertContainsOnlyInstancesOf(DummyNavigationLink::class, $found);
    }

    public function test_no_route_is_looked_up_with_no_query(): void
    {
        $this->queryLogger->queries = [];

        self::assertSame([], (new LinkHolders(new LinkHolderRepository()))->findLinkingTo($this->entityManager, []));
        self::assertSame([], $this->queryLogger->queries);
    }

    public function test_the_routes_are_looked_up_in_chunks(): void
    {
        $routes = [$this->route('/a'), $this->route('/b'), $this->route('/c')];
        foreach ($routes as $route) {
            $this->link($route);
        }
        $this->entityManager->flush();
        $this->queryLogger->queries = [];

        $found = (new LinkHolders(new LinkHolderRepository(), 2))->findLinkingTo($this->entityManager, array_map(static fn (Route $route): string => (string) $route->getId(), $routes));

        self::assertCount(3, $found);
        self::assertCount(2, $this->queryLogger->queries);
    }

    public function test_a_link_association_inherited_from_a_parent_entity_is_looked_up_on_the_parent_only(): void
    {
        $metadata = new ClassMetadata(DummyNavigationLink::class);
        $metadata->mapManyToOne(['fieldName' => 'route', 'targetEntity' => Route::class, 'inherited' => DummyNavigationLink::class]);
        $metadataFactory = $this->createStub(ClassMetadataFactory::class);
        $metadataFactory->method('getAllMetadata')->willReturn([$metadata]);
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getMetadataFactory')->willReturn($metadataFactory);

        self::assertSame([], (new LinkHolders(new LinkHolderRepository()))->linkClasses($entityManager));
    }

    private function route(string $path): Route
    {
        $route = (new Route())->setPath($path)->setName($path);
        $this->persist($route);

        return $route;
    }

    private function link(?Route $route): DummyNavigationLink
    {
        $link = new DummyNavigationLink();
        $link->route = $route;

        return $this->persist($link);
    }
}
