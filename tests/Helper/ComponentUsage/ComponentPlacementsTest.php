<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Helper\ComponentUsage;

use ApiPlatform\Metadata\IriConverterInterface;
use Silverback\ApiComponentsBundle\DataProvider\PageDataProvider;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractComponent;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentGroup;
use Silverback\ApiComponentsBundle\Helper\ComponentUsage\ComponentPlacements;
use Silverback\ApiComponentsBundle\Metadata\PageDataMetadata;
use Silverback\ApiComponentsBundle\Metadata\PageDataPropertyMetadata;
use Silverback\ApiComponentsBundle\Metadata\Provider\PageDataMetadataProvider;
use Silverback\ApiComponentsBundle\Repository\Core\ComponentUsageRepository;
use Silverback\ApiComponentsBundle\Repository\Core\RouteRepository;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyComponent;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyComponentWithRelations;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyPublishableComponent;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\PageDataWithComponent;
use Silverback\ApiComponentsBundle\Tests\Helper\OrphanedResource\OrphanedResourceDatabaseTestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;

class ComponentPlacementsTest extends OrphanedResourceDatabaseTestCase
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
        $this->position($this->groupOf($container), $component);
        $holdsContainer = $this->pageData(publishableComponent: $container);
        $holdsBoth = $this->pageData($component, $container);
        $this->pageData($this->persist(new DummyComponent()));

        $this->assertPlacements([$holdsContainer, $holdsBoth], $component);
        $this->assertPlacements([$holdsContainer, $holdsBoth], $container);
    }

    public function test_a_draft_that_owns_a_group_stands_for_its_published_component(): void
    {
        $published = $this->persist(new DummyPublishableComponent());
        $draft = $this->persist((new DummyPublishableComponent())->setPublishedResource($published));
        $component = new DummyComponent();
        $this->position($this->groupOf($draft), $component);
        $pageData = $this->pageData(publishableComponent: $published);

        $this->assertPlacements([$pageData], $component);
    }

    public function test_only_a_component_placed_nowhere_follows_the_associations_holding_it(): void
    {
        $page = $this->page();
        $other = $this->page();
        $holder = new DummyComponentWithRelations();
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
        [$top, $middle] = [new DummyComponentWithRelations(), $this->persist(new DummyComponentWithRelations())];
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
        self::assertSame(['pages' => [], 'pageData' => []], $this->placements()->find(new DummyComponent()));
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

        return new ComponentPlacements($this->registry, $this->componentRelations, new ComponentUsageRepository($this->registry, $this->componentRelations), new PageDataProvider(
            new RequestStack(),
            $this->createStub(RouteRepository::class),
            $this->createStub(IriConverterInterface::class),
            $metadataProvider,
            $this->registry,
            $this->createStub(Security::class),
        ));
    }
}
