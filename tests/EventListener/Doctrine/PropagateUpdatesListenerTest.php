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
use ApiPlatform\Metadata\ResourceAccessCheckerInterface;
use ApiPlatform\Metadata\ResourceClassResolverInterface;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\UnitOfWork;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Annotation\Publishable;
use Silverback\ApiComponentsBundle\AttributeReader\PublishableAttributeReader;
use Silverback\ApiComponentsBundle\DataProvider\PageDataProvider;
use Silverback\ApiComponentsBundle\Entity\Core\CollaborationState;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentPosition;
use Silverback\ApiComponentsBundle\Entity\Core\Page;
use Silverback\ApiComponentsBundle\Entity\Core\Route;
use Silverback\ApiComponentsBundle\Entity\Core\SiteConfigParameter;
use Silverback\ApiComponentsBundle\EventListener\Console\FixtureLoadListener;
use Silverback\ApiComponentsBundle\EventListener\Doctrine\PropagateUpdatesListener;
use Silverback\ApiComponentsBundle\Helper\ComponentUsage\ComponentRelations;
use Silverback\ApiComponentsBundle\HttpCache\HttpCachePurger;
use Silverback\ApiComponentsBundle\HttpCache\PublicContentPurger;
use Silverback\ApiComponentsBundle\HttpCache\PublicContentReader;
use Silverback\ApiComponentsBundle\HttpCache\ResourceChangedPropagatorInterface;
use Silverback\ApiComponentsBundle\Repository\Core\ComponentPositionRepository;
use Silverback\ApiComponentsBundle\Repository\Core\PublicContentRepository;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyComponent;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyPublishableComponent;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\PageData;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Contracts\Service\ResetInterface;

class PropagateUpdatesListenerTest extends TestCase
{
    public function test_a_reset_after_a_flush_that_never_completed_leaves_nothing_for_the_next_flush(): void
    {
        $positionRepository = $this->createMock(ComponentPositionRepository::class);
        $positionRepository->expects(self::never())->method('findByPageDataProperties');
        $collectionRepository = $this->createMock(EntityRepository::class);
        $collectionRepository->expects(self::never())->method('findBy');
        $listener = $this->listener($positionRepository, $collectionRepository);

        $listener->onFlush(new OnFlushEventArgs($this->entityManager([new PageData()], ['title' => ['old', 'new']])));

        self::assertInstanceOf(ResetInterface::class, $listener);
        $listener->reset();

        $listener->postFlush(new PostFlushEventArgs($this->entityManager([], [])));
    }

    public function test_without_a_reset_the_next_flush_propagates_what_the_unfinished_flush_collected(): void
    {
        $positionRepository = $this->createMock(ComponentPositionRepository::class);
        $positionRepository->expects(self::once())->method('findByPageDataProperties')->with(['title'])->willReturn([]);
        $collectionRepository = $this->createMock(EntityRepository::class);
        $collectionRepository->expects(self::once())->method('findBy')->willReturn([]);
        $listener = $this->listener($positionRepository, $collectionRepository);

        $listener->onFlush(new OnFlushEventArgs($this->entityManager([new PageData()], ['title' => ['old', 'new']])));
        $listener->postFlush(new PostFlushEventArgs($this->entityManager([], [])));
    }

    public function test_the_properties_changed_on_every_page_data_resource_of_a_flush_are_looked_up_once_each_and_forgotten_after_it(): void
    {
        $first = new PageData();
        $second = new PageData();
        $positionRepository = $this->createMock(ComponentPositionRepository::class);
        $positionRepository->expects(self::once())->method('findByPageDataProperties')->with(['title', 'component', 'mainSlot'])->willReturn([]);
        $listener = $this->listener($positionRepository, $this->createStub(EntityRepository::class));

        $listener->onFlush(new OnFlushEventArgs($this->entityManager([], static fn (PageData $pageData): array => $pageData === $first
            ? ['title' => ['old', 'new'], 'component' => [null, null]]
            : ['title' => ['old', 'new'], 'mainSlot' => [null, null]], [$first, $second])));
        $listener->postFlush(new PostFlushEventArgs($this->entityManager([], [])));
        $listener->onFlush(new OnFlushEventArgs($this->entityManager([], [])));
        $listener->postFlush(new PostFlushEventArgs($this->entityManager([], [])));
    }

    public function test_while_fixtures_load_a_flush_collects_and_propagates_nothing(): void
    {
        $positionRepository = $this->createMock(ComponentPositionRepository::class);
        $positionRepository->expects(self::never())->method('findByPageDataProperties');
        $collectionRepository = $this->createMock(EntityRepository::class);
        $collectionRepository->expects(self::never())->method('findBy');
        $propagator = $this->createMock(ResourceChangedPropagatorInterface::class);
        $propagator->expects(self::never())->method('add');
        $propagator->expects(self::never())->method('propagate');
        $fixtureLoad = new FixtureLoadListener();
        $fixtureLoad->onConsoleCommand(new ConsoleCommandEvent(new Command('doctrine:fixtures:load'), new ArrayInput([]), new NullOutput()));
        $listener = $this->listener($positionRepository, $collectionRepository, $propagator, $fixtureLoad);

        $listener->onFlush(new OnFlushEventArgs($this->entityManager([new PageData()], ['title' => ['old', 'new']])));
        $listener->postFlush(new PostFlushEventArgs($this->entityManager([], [])));
    }

    public function test_after_the_fixture_load_terminates_a_flush_propagates_again(): void
    {
        $positionRepository = $this->createStub(ComponentPositionRepository::class);
        $positionRepository->method('findByPageDataProperties')->willReturn([]);
        $collectionRepository = $this->createStub(EntityRepository::class);
        $collectionRepository->method('findBy')->willReturn([]);
        $propagator = $this->createMock(ResourceChangedPropagatorInterface::class);
        $propagator->expects(self::atLeastOnce())->method('add');
        $propagator->expects(self::once())->method('propagate');
        $fixtureLoad = new FixtureLoadListener();
        $command = new Command('doctrine:fixtures:load');
        $fixtureLoad->onConsoleCommand(new ConsoleCommandEvent($command, new ArrayInput([]), new NullOutput()));
        $fixtureLoad->onConsoleTerminate(new ConsoleTerminateEvent($command, new ArrayInput([]), new NullOutput(), Command::SUCCESS));
        $listener = $this->listener($positionRepository, $collectionRepository, $propagator, $fixtureLoad);

        $listener->onFlush(new OnFlushEventArgs($this->entityManager([new PageData()], ['title' => ['old', 'new']])));
        $listener->postFlush(new PostFlushEventArgs($this->entityManager([], [])));
    }

    public function test_a_site_config_write_never_looks_up_collection_components_and_still_propagates(): void
    {
        $collectionRepository = $this->createMock(EntityRepository::class);
        $collectionRepository->expects(self::never())->method('findBy');
        $propagator = $this->createMock(ResourceChangedPropagatorInterface::class);
        $propagator->expects(self::once())->method('add');
        $propagator->expects(self::once())->method('propagate');
        $listener = $this->listener($this->createStub(ComponentPositionRepository::class), $collectionRepository, $propagator, resourceClass: SiteConfigParameter::class);

        $listener->onFlush(new OnFlushEventArgs($this->entityManager([(new SiteConfigParameter())->setKey('maintenanceModeEnabled')], ['value' => [null, 'true']])));
        $listener->postFlush(new PostFlushEventArgs($this->entityManager([], [])));
    }

    public function test_a_write_to_a_subclass_of_site_config_never_looks_up_collection_components(): void
    {
        $collectionRepository = $this->createMock(EntityRepository::class);
        $collectionRepository->expects(self::never())->method('findBy');
        $listener = $this->listener($this->createStub(ComponentPositionRepository::class), $collectionRepository, resourceClass: PropagateUpdatesSiteConfigParameter::class);

        $listener->onFlush(new OnFlushEventArgs($this->entityManager([(new PropagateUpdatesSiteConfigParameter())->setKey('siteName')], ['value' => [null, 'CWA']])));
        $listener->postFlush(new PostFlushEventArgs($this->entityManager([], [])));
    }

    public function test_a_collaboration_state_write_collects_and_propagates_nothing(): void
    {
        $propagator = $this->createMock(ResourceChangedPropagatorInterface::class);
        $propagator->expects(self::never())->method('add');
        $collectionRepository = $this->createMock(EntityRepository::class);
        $collectionRepository->expects(self::never())->method('findBy');
        $state = (new CollaborationState())->setComponent(new DummyPublishableComponent());
        $listener = $this->listener($this->createStub(ComponentPositionRepository::class), $collectionRepository, $propagator, resourceClass: CollaborationState::class);

        $listener->onFlush(new OnFlushEventArgs($this->entityManager([$state], ['state' => [null, 'AQID']], [$state], [$state])));
        $listener->postFlush(new PostFlushEventArgs($this->entityManager([], [])));
    }

    /**
     * @return iterable<string, array{object, array<string, array<mixed>>, bool}>
     */
    public static function updatedEntities(): iterable
    {
        yield 'a publishable component whose publication date changed' => [new DummyPublishableComponent(), ['publishedAt' => [null, new \DateTime()]], true];
        yield 'a publishable component whose content changed' => [new DummyPublishableComponent(), ['reference' => ['old', 'new']], false];
        yield 'a component which is not publishable' => [new DummyComponent(), ['publishedAt' => [null, new \DateTime()]], false];
        yield 'a publishable resource which is not a component' => [new PropagateUpdatesPublishableResource(), ['publishedAt' => [null, new \DateTime()]], false];
    }

    #[DataProvider('updatedEntities')]
    public function test_only_a_change_to_the_publication_date_of_a_publishable_component_propagates_the_positions_holding_it(object $entity, array $changeSet, bool $propagatesPositions): void
    {
        $position = new ComponentPosition();
        $positionRepository = $this->createMock(ComponentPositionRepository::class);
        $positionRepository->expects($propagatesPositions ? self::once() : self::never())->method('findByComponent')->with($entity)->willReturn([$position]);
        $propagator = $this->createStub(ResourceChangedPropagatorInterface::class);
        $added = [];
        $propagator->method('add')->willReturnCallback(static function (object $item, ?string $type) use (&$added): void {
            $added[] = [$item, $type];
        });
        $listener = $this->listener($positionRepository, $this->createStub(EntityRepository::class), $propagator, publishableAttributeReader: new PublishableAttributeReader($this->createStub(ManagerRegistry::class)));

        $listener->onFlush(new OnFlushEventArgs($this->entityManager([], $changeSet, [$entity])));

        self::assertSame($propagatesPositions, \in_array([$position, 'updated'], $added, true));
    }

    /**
     * @return iterable<string, array{array<string, array<mixed>>, bool}>
     */
    public static function routeChanges(): iterable
    {
        yield 'a new path' => [['path' => ['/old', '/new']], true];
        yield 'a new live date' => [['liveAt' => [null, new \DateTime()]], false];
    }

    #[DataProvider('routeChanges')]
    public function test_only_a_new_route_path_propagates_the_page_and_page_data_holding_the_route(array $changeSet, bool $propagatesRoutables): void
    {
        $page = new Page();
        $pageData = new PageData();
        $route = (new Route())->setPage($page)->setPageData($pageData);
        $propagator = $this->createStub(ResourceChangedPropagatorInterface::class);
        $added = [];
        $propagator->method('add')->willReturnCallback(static function (object $item, ?string $type) use (&$added): void {
            $added[] = [$item, $type];
        });
        $listener = $this->listener($this->createStub(ComponentPositionRepository::class), $this->createStub(EntityRepository::class), $propagator, resourceClass: Route::class);

        $listener->onFlush(new OnFlushEventArgs($this->entityManager([], $changeSet, [$route])));

        self::assertSame($propagatesRoutables ? [[$route, 'updated'], [$page, 'updated'], [$pageData, 'updated']] : [[$route, 'updated']], $added);
    }

    public function test_without_a_publishable_attribute_reader_a_publication_change_propagates_no_positions(): void
    {
        $positionRepository = $this->createMock(ComponentPositionRepository::class);
        $positionRepository->expects(self::never())->method('findByComponent');
        $listener = $this->listener($positionRepository, $this->createStub(EntityRepository::class));

        $listener->onFlush(new OnFlushEventArgs($this->entityManager([], ['publishedAt' => [null, new \DateTime()]], [new DummyPublishableComponent()])));
    }

    public function test_a_publishable_component_inserted_with_a_publication_date_propagates_no_positions_of_its_own(): void
    {
        $positionRepository = $this->createMock(ComponentPositionRepository::class);
        $positionRepository->expects(self::never())->method('findByComponent');
        $listener = $this->listener($positionRepository, $this->createStub(EntityRepository::class), publishableAttributeReader: new PublishableAttributeReader($this->createStub(ManagerRegistry::class)));

        $listener->onFlush(new OnFlushEventArgs($this->entityManager([new DummyPublishableComponent()], ['publishedAt' => [null, new \DateTime()]])));
    }

    public function test_what_a_flush_takes_off_public_pages_is_purged_before_the_propagators_run_and_forgotten_by_a_reset(): void
    {
        $httpCachePurger = $this->createMock(HttpCachePurger::class);
        $httpCachePurger->expects(self::once())->method('canPurgeTags')->willReturn(true);
        $httpCachePurger->expects(self::exactly(2))->method('addTags')->with([]);
        $registry = $this->createStub(ManagerRegistry::class);
        $publicContentPurger = new PublicContentPurger(
            $httpCachePurger,
            new PublicContentReader($this->createStub(ResourceAccessCheckerInterface::class), new TokenStorage(), new PublicContentRepository()),
            $this->createStub(IriConverterInterface::class),
            $this->createStub(ResourceClassResolverInterface::class),
            new ComponentRelations($registry, new PublishableAttributeReader($registry)),
            new PublicContentRepository(),
        );
        $listener = new PropagateUpdatesListener(
            $this->createStub(IriConverterInterface::class),
            $registry,
            [],
            $this->createStub(ResourceClassResolverInterface::class),
            $this->createStub(PageDataProvider::class),
            $this->createStub(ComponentPositionRepository::class),
            publicContentPurger: $publicContentPurger,
        );

        $listener->onFlush(new OnFlushEventArgs($this->entityManager([], [])));
        $listener->postFlush(new PostFlushEventArgs($this->entityManager([], [])));
        $listener->reset();
        $listener->postFlush(new PostFlushEventArgs($this->entityManager([], [])));
    }

    private function listener(ComponentPositionRepository $positionRepository, EntityRepository $collectionRepository, ?ResourceChangedPropagatorInterface $propagator = null, ?FixtureLoadListener $fixtureLoad = null, ?PublishableAttributeReader $publishableAttributeReader = null, string $resourceClass = PageData::class): PropagateUpdatesListener
    {
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getRepository')->willReturn($collectionRepository);
        $iriConverter = $this->createStub(IriConverterInterface::class);
        $iriConverter->method('getIriFromResource')->willReturn('/page_data/page_datas/1');
        $resourceClassResolver = $this->createStub(ResourceClassResolverInterface::class);
        $resourceClassResolver->method('getResourceClass')->willReturn($resourceClass);
        $pageDataProvider = $this->createStub(PageDataProvider::class);
        $pageDataProvider->method('findPageDataComponentMetadata')->willReturn([]);

        return new PropagateUpdatesListener(
            $iriConverter,
            $registry,
            [$propagator ?? $this->createStub(ResourceChangedPropagatorInterface::class)],
            $resourceClassResolver,
            $pageDataProvider,
            $positionRepository,
            null,
            $fixtureLoad,
            $publishableAttributeReader,
        );
    }

    /**
     * @param list<object>                         $insertions
     * @param array<string, array<mixed>>|\Closure $changeSet
     * @param list<object>                         $updates
     * @param list<object>                         $deletions
     */
    private function entityManager(array $insertions, array|\Closure $changeSet, array $updates = [], array $deletions = []): EntityManagerInterface
    {
        $unitOfWork = $this->createStub(UnitOfWork::class);
        $unitOfWork->method('getScheduledEntityInsertions')->willReturn($insertions);
        $unitOfWork->method('getScheduledEntityUpdates')->willReturn($updates);
        $unitOfWork->method('getScheduledEntityDeletions')->willReturn($deletions);
        $unitOfWork->method('getScheduledCollectionUpdates')->willReturn([]);
        $unitOfWork->method('getScheduledCollectionDeletions')->willReturn([]);
        $unitOfWork->method('getEntityChangeSet')->willReturnCallback($changeSet instanceof \Closure ? $changeSet : static fn (): array => $changeSet);

        $classMetadata = $this->createStub(ClassMetadata::class);
        $classMetadata->method('getAssociationMappings')->willReturn(['component' => ['inversedBy' => null]]);

        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getUnitOfWork')->willReturn($unitOfWork);
        $entityManager->method('getClassMetadata')->willReturn($classMetadata);

        return $entityManager;
    }
}

#[Publishable]
class PropagateUpdatesPublishableResource
{
}

class PropagateUpdatesSiteConfigParameter extends SiteConfigParameter
{
}
