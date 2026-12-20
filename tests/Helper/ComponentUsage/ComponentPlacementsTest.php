<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Helper\ComponentUsage;

use ApiPlatform\Metadata\IriConverterInterface;
use Cwa\ApiBundle\AttributeReader\PublishableAttributeReader;
use Cwa\ApiBundle\DataProvider\PageDataProvider;
use Cwa\ApiBundle\Entity\Core\AbstractComponent;
use Cwa\ApiBundle\Entity\Core\ComponentGroup;
use Cwa\ApiBundle\Helper\ComponentUsage\ComponentPlacements;
use Cwa\ApiBundle\Metadata\PageDataMetadata;
use Cwa\ApiBundle\Metadata\PageDataPropertyMetadata;
use Cwa\ApiBundle\Metadata\Provider\PageDataMetadataProvider;
use Cwa\ApiBundle\Repository\Core\AbstractPageDataRepository;
use Cwa\ApiBundle\Repository\Core\RouteRepository;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyComponent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyComponentWithRelations;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyPublishableComponent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\PageDataWithComponent;
use Cwa\ApiBundle\Tests\Helper\HealthCheck\Content\ContentHealthDatabaseTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;

class ComponentPlacementsTest extends ContentHealthDatabaseTestCase
{
    public function test_the_pages_of_a_component_are_those_of_its_groups_its_layouts_and_every_container_above_it(): void
    {
        [$outer, $inner, $component] = [new DummyComponent(), new DummyComponent(), new DummyComponent()];
        $own = $this->page();
        $above = $this->page();
        $onLayout = $this->page();
        $this->page();
        $onLayout->layout = $this->layout();
        $layoutGroup = $this->group('layout');
        $onLayout->layout->addComponentGroup($layoutGroup);
        $this->position($this->groupOf($own), $component);
        $this->position($this->groupOf($above), $outer);
        $this->position($layoutGroup, $outer);
        $this->position($this->groupOf($outer), $inner);
        $this->position($this->groupOf($inner), $component);

        $this->assertPlacements([$own, $above, $onLayout], $component);
        $this->assertPlacements([$above, $onLayout], $inner);
    }

    public function test_the_page_data_of_a_component_holds_it_or_a_container_above_it(): void
    {
        [$container, $component] = [new DummyPublishableComponent(), new DummyComponent()];
        $container->setPublishedAt(new \DateTime('-1 day'));
        $this->position($this->groupOf($container), $component);
        $holdsContainer = $this->pageData(publishableComponent: $container);
        $holdsBoth = $this->pageData($component, $container);
        $this->pageData($this->persist(new DummyComponent()));

        $this->assertPlacements([$holdsContainer, $holdsBoth], $component);
        $this->assertPlacements([$holdsContainer, $holdsBoth], $container);
    }

    public function test_a_draft_that_owns_a_group_stands_for_its_published_component(): void
    {
        $published = $this->persist((new DummyPublishableComponent())->setPublishedAt(new \DateTime('-1 day')));
        $draft = $this->persist((new DummyPublishableComponent())->setPublishedResource($published));
        $component = new DummyComponent();
        $this->position($this->groupOf($draft), $component);
        $pageData = $this->pageData(publishableComponent: $published);

        $this->assertPlacements([$pageData], $component);
    }

    /**
     * @return iterable<string, array{?string}>
     */
    public static function provideDatesThatAreNotActive(): iterable
    {
        yield 'never published' => [null];
        yield 'scheduled' => ['+1 day'];
    }

    #[DataProvider('provideDatesThatAreNotActive')]
    public function test_a_container_that_is_not_published_holds_back_what_it_holds_unless_asked_to_climb_through_it(?string $publishedAt): void
    {
        $page = $this->page();
        $container = (new DummyPublishableComponent())->setPublishedAt(null === $publishedAt ? null : new \DateTime($publishedAt));
        $this->position($this->groupOf($page), $container);
        $holder = (new DummyComponentWithRelations())->setPublishedAt(null === $publishedAt ? null : new \DateTime($publishedAt));
        $this->position($this->groupOf($page), $holder);
        [$inside, $deeper, $held] = [new DummyComponent(), new DummyComponent(), $this->persist(new DummyComponent())];
        $this->position($this->groupOf($container), $inside);
        $this->position($this->groupOf($inside), $deeper);
        $holder->photo = $held;
        $this->entityManager->flush();

        foreach ([$inside, $deeper, $held] as $component) {
            $found = $this->placements()->find($component);
            self::assertSame([[], true], [array_map($this->iri(...), [...$found['pages'], ...$found['pageData']]), $found['heldBack'] ?? null]);
            $climbed = $this->placements()->find($component, throughInactive: true);
            self::assertSame([[$this->iri($page)], false], [array_map($this->iri(...), $climbed['pages']), $climbed['heldBack'] ?? null]);
        }
    }

    public function test_a_component_held_back_by_one_container_keeps_the_pages_another_reaches(): void
    {
        $live = $this->page();
        $container = $this->containerOn($other = $this->page());
        $hidden = new DummyPublishableComponent();
        $this->position($this->groupOf($this->page()), $hidden);
        $component = new DummyComponent();
        $this->position($this->groupOf($hidden), $component);
        $this->position($this->groupOf($container), $component);
        $this->position($this->groupOf($live), $component);
        $this->entityManager->flush();

        $found = $this->placements()->find($component);

        self::assertEqualsCanonicalizing(array_map($this->iri(...), [$live, $other]), array_map($this->iri(...), $found['pages']));
        self::assertTrue($found['heldBack'] ?? null);
    }

    public function test_a_component_under_a_binned_position_is_binned_at_any_depth_and_the_position_gives_no_page(): void
    {
        $page = $this->page();
        $container = $this->persist(self::publishedHolder());
        $binned = $this->position($this->groupOf($page), $container);
        [$inside, $held, $elsewhere, $nowhere] = [new DummyComponent(), $this->persist(new DummyComponent()), new DummyComponent(), $this->persist(new DummyComponent())];
        $this->position($this->groupOf($container), $inside);
        $this->position($this->groupOf($inside), $elsewhere);
        $this->position($this->groupOf($page), $elsewhere);
        $container->photo = $held;
        $binned->bin(new \DateTimeImmutable());
        $this->entityManager->flush();

        foreach ([$container, $inside, $held] as $component) {
            self::assertSame(['pages' => [], 'pageData' => [], 'heldBack' => false, 'isBinned' => true], $this->placements()->find($component));
        }
        $found = $this->placements()->find($elsewhere);
        self::assertSame([[$this->iri($page)], true], [array_map($this->iri(...), $found['pages']), $found['isBinned']]);
        self::assertFalse($this->placements()->find($nowhere)['isBinned']);
    }

    public function test_only_a_component_placed_nowhere_follows_the_associations_holding_it(): void
    {
        $page = $this->page();
        $other = $this->page();
        $holder = self::publishedHolder();
        $this->position($this->groupOf($page), $holder);
        [$unplaced, $inside, $placed, $inPageData, $inContainer, $ownerless] = [new DummyComponent(), new DummyComponent(), new DummyComponent(), new DummyComponent(), new DummyComponent(), new DummyComponent()];
        $this->position($this->groupOf($unplaced), $inside);
        $this->position($this->groupOf($other), $placed);
        $pageData = $this->pageData($this->persist($inPageData));
        $container = $this->persist(new DummyComponent());
        $this->position($this->groupOf($container), $inContainer);
        $this->position($this->group('ownerless'), $ownerless);
        foreach ([$unplaced, $placed, $inPageData, $inContainer, $ownerless] as $held) {
            $holder->photos->add($held);
        }

        $this->assertPlacements([$page], $unplaced);
        $this->assertPlacements([$page], $inside);
        $this->assertPlacements([$page], $ownerless);
        $this->assertPlacements([$other], $placed);
        $this->assertPlacements([$pageData], $inPageData);
        $this->assertPlacements([], $inContainer);
    }

    public function test_associations_are_followed_through_holders_placed_nowhere(): void
    {
        $page = $this->page();
        [$top, $middle] = [self::publishedHolder(), $this->persist(self::publishedHolder())];
        $this->position($this->groupOf($page), $top);
        $component = $this->persist(new DummyComponent());
        $top->photo = $middle;
        $middle->photo = $component;

        $this->assertPlacements([$page], $component);
    }

    public function test_a_cycle_ends_and_a_component_with_no_row_is_placed_nowhere(): void
    {
        [$one, $two] = [new DummyComponentWithRelations(), new DummyComponentWithRelations()];
        $this->position($this->groupOf($one), $two);
        $this->position($this->groupOf($two), $one);
        $one->photo = $two;
        $two->photo = $one;
        $three = $this->persist(new DummyComponentWithRelations());
        $three->photo = $three;

        $this->assertPlacements([], $one);
        $this->assertPlacements([], $three);
        $this->queryLogger->queries = [];
        self::assertSame(['pages' => [], 'pageData' => [], 'heldBack' => false, 'isBinned' => false], $this->placements()->find(new DummyComponent()));
        self::assertSame([], $this->queryLogger->queries);
    }

    public function test_a_level_of_containers_is_one_query_however_many_there_are(): void
    {
        $component = new DummyComponent();
        $page = $this->page();
        $count = function () use ($component): int {
            $this->entityManager->flush();
            $this->queryLogger->queries = [];
            $this->placements()->find($component);

            return \count($this->queryLogger->queries);
        };
        $this->position($this->groupOf($this->containerOn($page)), $component);
        $one = $count();
        for ($i = 0; $i < 5; ++$i) {
            $this->position($this->groupOf($this->containerOn($page)), $component);
        }

        self::assertSame(5, $one);
        self::assertSame($one, $count());
    }

    private static function publishedHolder(): DummyComponentWithRelations
    {
        $holder = new DummyComponentWithRelations();
        $holder->setPublishedAt(new \DateTime('-1 day'));

        return $holder;
    }

    private function containerOn(object $owner): DummyComponent
    {
        $container = new DummyComponent();
        $this->position($this->groupOf($owner), $container);

        return $container;
    }

    private function groupOf(object $owner): ComponentGroup
    {
        $group = $this->group('group-' . bin2hex(random_bytes(8)));
        $this->persist($owner)->addComponentGroup($group);

        return $group;
    }

    private function pageData(?DummyComponent $component = null, ?DummyPublishableComponent $publishableComponent = null): PageDataWithComponent
    {
        $pageData = new PageDataWithComponent();
        $pageData->page = $this->page();
        $pageData->component = $component;
        $pageData->publishableComponent = $publishableComponent;

        return $this->persist($pageData);
    }

    /**
     * @param list<object> $expected
     */
    private function assertPlacements(array $expected, AbstractComponent $component): void
    {
        $this->entityManager->flush();
        $found = $this->placements()->find($component);

        self::assertEqualsCanonicalizing(array_map($this->iri(...), $expected), array_map($this->iri(...), [...$found['pages'], ...$found['pageData']]));
    }

    private function placements(): ComponentPlacements
    {
        $pageDataMetadata = new PageDataMetadata(PageDataWithComponent::class);
        $pageDataMetadata->addProperty(new PageDataPropertyMetadata('component', DummyComponent::class, 'DummyComponent'));
        $pageDataMetadata->addProperty(new PageDataPropertyMetadata('publishableComponent', DummyPublishableComponent::class, 'DummyPublishableComponent'));
        $metadataProvider = $this->createStub(PageDataMetadataProvider::class);
        $metadataProvider->method('createAll')->willReturn([$pageDataMetadata]);

        return new ComponentPlacements($this->registry, $this->componentRelations, new PageDataProvider(
            new RequestStack(),
            $this->createStub(RouteRepository::class),
            $this->createStub(IriConverterInterface::class),
            $metadataProvider,
            new AbstractPageDataRepository($this->registry),
            $this->createStub(Security::class),
        ), new PublishableAttributeReader($this->registry));
    }
}
