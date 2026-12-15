<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\EventListener\Doctrine;

use ApiPlatform\Metadata\IriConverterInterface;
use ApiPlatform\Metadata\ResourceClassResolverInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use PHPUnit\Framework\Attributes\DataProvider;
use Silverback\ApiComponentsBundle\DataProvider\PageDataProvider;
use Silverback\ApiComponentsBundle\Entity\Core\Route;
use Silverback\ApiComponentsBundle\EventListener\Doctrine\PropagateUpdatesListener;
use Silverback\ApiComponentsBundle\Helper\Link\LinkHolders;
use Silverback\ApiComponentsBundle\HttpCache\ResourceChangedPropagatorInterface;
use Silverback\ApiComponentsBundle\Repository\Core\ComponentPositionRepository;
use Silverback\ApiComponentsBundle\Repository\Core\LinkHolderRepository;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyComponent;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyNavigationLink;
use Silverback\ApiComponentsBundle\Tests\Helper\OrphanedResource\OrphanedResourceDatabaseTestCase;

final class PropagateUpdatesListenerLinkTest extends OrphanedResourceDatabaseTestCase
{
    /**
     * @var list<object>
     */
    private array $added = [];

    /**
     * @return iterable<string, array{\Closure(Route): void, bool}>
     */
    public static function routeChanges(): iterable
    {
        yield 'a new path' => [static fn (Route $route) => $route->setPath('/renamed'), true];
        yield 'a new live date' => [static fn (Route $route) => $route->setLiveAt(null), true];
        yield 'a new end date' => [static fn (Route $route) => $route->setLiveUntil(new \DateTimeImmutable('+1 day')), true];
        yield 'a new name' => [static fn (Route $route) => $route->setName('renamed'), false];
    }

    #[DataProvider('routeChanges')]
    public function test_a_change_to_what_a_link_shows_of_its_route_propagates_every_link_to_the_route(\Closure $change, bool $propagatesLinks): void
    {
        [$route, $links] = $this->routeWithLinks();
        $change($route);

        $this->onFlush($this->listener());

        $linked = array_map(static fn (DummyNavigationLink $link): string => (string) $link->getId(), $links);
        self::assertEqualsCanonicalizing($propagatesLinks ? $linked : [], $this->addedLinkIds());
    }

    public function test_the_routes_of_one_flush_are_looked_up_together_and_forgotten_after_it(): void
    {
        [$route] = $this->routeWithLinks();
        [$other] = $this->routeWithLinks('/other');
        $route->setPath('/renamed');
        $other->setPath('/other-renamed');
        $listener = $this->listener();
        $this->queryLogger->queries = [];

        $this->onFlush($listener);
        self::assertCount(1, array_filter($this->queryLogger->queries, static fn (string $sql): bool => str_contains($sql, 'route_id IN')));
        self::assertCount(4, $this->addedLinkIds());
        $this->entityManager->flush();
        $this->added = [];
        $this->queryLogger->queries = [];
        $listener->onFlush(new OnFlushEventArgs($this->entityManager));

        self::assertSame([], $this->addedLinkIds());
        self::assertSame([], array_filter($this->queryLogger->queries, static fn (string $sql): bool => str_contains($sql, 'route_id IN')));
    }

    /**
     * @return iterable<string, array{bool, int}>
     */
    public static function unfinishedFlushes(): iterable
    {
        yield 'reset' => [true, 0];
        yield 'not reset' => [false, 1];
    }

    #[DataProvider('unfinishedFlushes')]
    public function test_a_reset_forgets_the_routes_a_flush_that_never_completed_collected(bool $reset, int $lookups): void
    {
        [$route] = $this->routeWithLinks();
        $doomed = $this->persist(new DummyComponent());
        $this->entityManager->flush();
        $route->setPath('/renamed');
        $this->entityManager->remove($doomed);
        $listener = $this->listener(static function (object $resource) use ($doomed): string {
            if ($resource === $doomed) {
                throw new \RuntimeException('The flush never completes.');
            }

            return '/iri';
        });
        try {
            $this->onFlush($listener);
            self::fail('The flush completed.');
        } catch (\RuntimeException) {
        }
        $this->entityManager->clear();
        if ($reset) {
            $listener->reset();
        }
        $this->queryLogger->queries = [];

        $listener->onFlush(new OnFlushEventArgs($this->entityManager));

        self::assertCount($lookups, array_filter($this->queryLogger->queries, static fn (string $sql): bool => str_contains($sql, 'route_id IN')));
    }

    /**
     * @return array{Route, list<DummyNavigationLink>}
     */
    private function routeWithLinks(string $path = '/about'): array
    {
        $route = (new Route())->setPath($path)->setName($path);
        $this->persist($route);
        $links = [];
        for ($i = 0; $i < 2; ++$i) {
            $links[] = $link = new DummyNavigationLink();
            $link->route = $route;
            $this->persist($link);
        }
        $this->entityManager->flush();

        return [$route, $links];
    }

    private function onFlush(PropagateUpdatesListener $listener): void
    {
        $this->entityManager->getUnitOfWork()->computeChangeSets();
        $listener->onFlush(new OnFlushEventArgs($this->entityManager));
    }

    private function listener(?\Closure $iri = null): PropagateUpdatesListener
    {
        $iriConverter = $this->createStub(IriConverterInterface::class);
        $iriConverter->method('getIriFromResource')->willReturnCallback($iri ?? static fn (): string => '/iri');
        $resourceClassResolver = $this->createStub(ResourceClassResolverInterface::class);
        $resourceClassResolver->method('getResourceClass')->willReturnCallback(static fn (object $resource): string => $resource::class);
        $pageDataProvider = $this->createStub(PageDataProvider::class);
        $pageDataProvider->method('findPageDataComponentMetadata')->willReturn([]);
        $propagator = $this->createStub(ResourceChangedPropagatorInterface::class);
        $propagator->method('add')->willReturnCallback(function (object $item): void {
            $this->added[] = $item;
        });

        return new PropagateUpdatesListener($iriConverter, $this->registry, [$propagator], $resourceClassResolver, $pageDataProvider, $this->createStub(ComponentPositionRepository::class), linkHolders: new LinkHolders(new LinkHolderRepository()));
    }

    /**
     * @return list<string>
     */
    private function addedLinkIds(): array
    {
        return array_values(array_unique(array_map(
            static fn (DummyNavigationLink $link): string => (string) $link->getId(),
            array_values(array_filter($this->added, static fn (object $item): bool => $item instanceof DummyNavigationLink)),
        )));
    }
}
