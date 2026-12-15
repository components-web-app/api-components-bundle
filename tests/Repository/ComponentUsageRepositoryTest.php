<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Repository;

use Silverback\ApiComponentsBundle\Entity\Core\AbstractComponent;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentGroup;
use Silverback\ApiComponentsBundle\Entity\Core\Layout;
use Silverback\ApiComponentsBundle\Entity\Core\Page;
use Silverback\ApiComponentsBundle\Entity\Core\Route;
use Silverback\ApiComponentsBundle\Repository\Core\ComponentUsageRepository;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyComponent;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyComponentWithRelations;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyPublishableComponent;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\PageDataWithComponent;
use Silverback\ApiComponentsBundle\Tests\Helper\OrphanedResource\OrphanedResourceDatabaseTestCase;

class ComponentUsageRepositoryTest extends OrphanedResourceDatabaseTestCase
{
    private ComponentUsageRepository $repository;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repository = new ComponentUsageRepository($this->registry, $this->componentRelations);
    }

    public function test_the_placements_above_a_component_name_the_group_whether_it_is_anchored_and_its_owner_by_published_id_and_class(): void
    {
        $component = $this->persist(new DummyComponent());
        $page = $this->page();
        $onPage = $this->groupOf($page);
        $this->position($onPage, $component);
        $published = $this->persist(new DummyPublishableComponent());
        $draft = $this->persist((new DummyPublishableComponent())->setPublishedResource($published));
        $inDraft = $this->groupOf($draft);
        $this->position($inDraft, $component);
        $this->entityManager->flush();

        $placements = $this->repository->findPlacementsAbove([$component->getId()->toString()]);
        usort($placements, static fn (array $a, array $b): int => $a['anchored'] <=> $b['anchored']);

        self::assertSame([
            ['component' => $component->getId()->toString(), 'group' => $inDraft->getId()->toString(), 'anchored' => false, 'owner' => $published->getId()->toString(), 'ownerClass' => DummyPublishableComponent::class],
            ['component' => $component->getId()->toString(), 'group' => $onPage->getId()->toString(), 'anchored' => true, 'owner' => null, 'ownerClass' => null],
        ], $placements);
    }

    public function test_the_pages_placing_groups_are_the_pages_owning_them_and_the_pages_using_a_layout_owning_them(): void
    {
        $owning = $this->page();
        $group = $this->groupOf($owning);
        $layout = $this->layout();
        $layoutGroup = $this->groupOf($layout);
        $usingLayout = $this->page();
        $usingLayout->layout = $layout;
        $this->page();
        $this->entityManager->flush();

        self::assertSame([], $this->repository->findPagesPlacingGroups([]));
        self::assertSame([$owning, $usingLayout], $this->repository->findPagesPlacingGroups([$group->getId()->toString(), $layoutGroup->getId()->toString()]));
    }

    public function test_the_group_owners_name_the_published_component_of_a_draft_owner(): void
    {
        $owner = $this->persist(new DummyComponent());
        $group = $this->groupOf($owner);
        $published = $this->persist(new DummyPublishableComponent());
        $draft = $this->persist((new DummyPublishableComponent())->setPublishedResource($published));
        $draftGroup = $this->groupOf($draft);
        $this->entityManager->flush();

        $owners = $this->repository->findGroupOwners();
        usort($owners, static fn (array $a, array $b): int => (null === $a['published']) <=> (null === $b['published']));

        self::assertSame([
            ['group' => $draftGroup->getId()->toString(), 'owner' => $draft->getId()->toString(), 'published' => $published->getId()->toString()],
            ['group' => $group->getId()->toString(), 'owner' => $owner->getId()->toString(), 'published' => null],
        ], $owners);
    }

    public function test_the_positions_found_hold_a_group_owner_a_relation_holder_or_the_published_component_of_a_draft_owner(): void
    {
        $page = $this->page();
        $owner = $this->persist(new DummyComponent());
        $this->groupOf($owner);
        $holder = $this->persist(new DummyComponentWithRelations());
        $holder->photo = $this->persist(new DummyComponent());
        $published = $this->persist(new DummyPublishableComponent());
        $draft = $this->persist((new DummyPublishableComponent())->setPublishedResource($published));
        $this->groupOf($draft);
        $holdsOwner = $this->position($this->groupOf($page), $owner);
        $holdsOwner->pageDataProperty = 'component';
        $holdsHolder = $this->position($this->groupOf($page), $holder);
        $holdsPublished = $this->position($this->groupOf($page), $published);
        $this->position($this->groupOf($page), $this->persist(new DummyComponent()));
        $this->entityManager->flush();

        $positions = $this->repository->findPositionsHoldingGroupOwnersOrRelationHolders();
        $expected = [
            ['component' => $owner->getId()->toString(), 'group' => $holdsOwner->componentGroup->getId()->toString(), 'pageDataProperty' => 'component'],
            ['component' => $holder->getId()->toString(), 'group' => $holdsHolder->componentGroup->getId()->toString(), 'pageDataProperty' => null],
            ['component' => $published->getId()->toString(), 'group' => $holdsPublished->componentGroup->getId()->toString(), 'pageDataProperty' => null],
        ];
        $sort = static fn (array $a, array $b): int => strcmp($a['component'], $b['component']);
        usort($positions, $sort);
        usort($expected, $sort);

        self::assertSame($expected, $positions);
    }

    public function test_the_pages_and_layouts_owning_groups_carry_what_a_location_shows(): void
    {
        $page = $this->page();
        $page->setTitle('About');
        $this->persist((new Route())->setPath('/about')->setName('about')->setPage($page));
        $group = $this->groupOf($page);
        $layout = $this->layout();
        $layoutGroup = $this->groupOf($layout);
        $this->entityManager->flush();

        self::assertSame([], $this->repository->findPagesOwningGroups([]));
        self::assertSame([], $this->repository->findLayoutsOwningGroups([]));
        $pages = $this->repository->findPagesOwningGroups([$group->getId()->toString(), $layoutGroup->getId()->toString()]);
        self::assertCount(1, $pages);
        self::assertSame(['group' => $group->getId()->toString(), 'isTemplate' => true, 'title' => 'About', 'routePath' => '/about'], array_diff_key($pages[0], ['id' => true]));
        self::assertTrue($page->getId()->equals($pages[0]['id']));
        $layouts = $this->repository->findLayoutsOwningGroups([$group->getId()->toString(), $layoutGroup->getId()->toString()]);
        self::assertCount(1, $layouts);
        self::assertSame(['group' => $layoutGroup->getId()->toString(), 'reference' => 'layout'], array_diff_key($layouts[0], ['id' => true]));
        self::assertTrue($layout->getId()->equals($layouts[0]['id']));
    }

    public function test_page_data_is_found_by_template_or_id_with_its_class_title_and_route_path(): void
    {
        $template = $this->page();
        $pageData = new PageDataWithComponent();
        $pageData->page = $template;
        $pageData->setTitle('Post');
        $this->persist($pageData);
        $this->persist((new Route())->setPath('/post')->setName('post')->setPageData($pageData));
        $this->entityManager->flush();

        $expected = ['class' => PageDataWithComponent::class, 'title' => 'Post', 'routePath' => '/post'];
        self::assertSame([], $this->repository->findPageDataUsingTemplates([]));
        self::assertSame([], $this->repository->findPageDataByIds([]));
        $byTemplate = $this->repository->findPageDataUsingTemplates([$template->getId()->toString()]);
        self::assertSame([['key' => $template->getId()->toString()] + $expected], array_map(static fn (array $row): array => array_diff_key($row, ['id' => true]), $byTemplate));
        self::assertTrue($pageData->getId()->equals($byTemplate[0]['id']));
        $byId = $this->repository->findPageDataByIds([$pageData->getId()->toString()]);
        self::assertSame([['key' => $pageData->getId()->toString()] + $expected], array_map(static fn (array $row): array => array_diff_key($row, ['id' => true]), $byId));
    }

    public function test_page_data_holding_components_and_its_set_component_properties_are_found_per_page_data(): void
    {
        $component = $this->persist(new DummyComponent());
        $other = $this->persist(new DummyComponent());
        $holding = new PageDataWithComponent();
        $holding->page = $this->page();
        $holding->component = $component;
        $this->persist($holding);
        $empty = new PageDataWithComponent();
        $empty->page = $this->page();
        $this->persist($empty);
        $this->entityManager->flush();

        self::assertSame([], $this->repository->findPageDataIdsByComponent([]));
        self::assertSame([$component->getId()->toString() => [$holding->getId()->toString()]], $this->repository->findPageDataIdsByComponent([$component->getId()->toString(), $other->getId()->toString()]));
        self::assertSame([], $this->repository->findOverriddenPageDataProperties([]));
        self::assertSame([$holding->getId()->toString() => ['component']], $this->repository->findOverriddenPageDataProperties([
            $holding->getId()->toString() => PageDataWithComponent::class,
            $empty->getId()->toString() => PageDataWithComponent::class,
        ]));
    }

    private function groupOf(Page|Layout|AbstractComponent $owner): ComponentGroup
    {
        $group = $this->group('group-' . bin2hex(random_bytes(4)));
        $owner->addComponentGroup($group);

        return $group;
    }
}
