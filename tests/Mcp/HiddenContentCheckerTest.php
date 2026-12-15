<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Mcp;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Silverback\ApiComponentsBundle\Entity\Core\Page;
use Silverback\ApiComponentsBundle\Mcp\HiddenContentChecker;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyComponent;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyComponentWithRelations;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyPublishableComponent;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\PageDataWithComponent;

#[CoversClass(HiddenContentChecker::class)]
final class HiddenContentCheckerTest extends ContentToolsTestCase
{
    public static function dates(): iterable
    {
        yield 'a draft route' => [null, true];
        yield 'a live route' => ['-1 day', false];
        yield 'a scheduled route' => ['+1 day', false];
    }

    #[DataProvider('dates')]
    public function test_a_page_is_hidden_only_while_its_route_has_no_date(?string $liveAt, bool $expected): void
    {
        $page = $this->page();
        $this->routeTo($page, null === $liveAt ? null : new \DateTimeImmutable($liveAt));

        self::assertSame($expected, $this->isPageHidden($page));
    }

    public function test_a_page_whose_route_has_ended_still_counts_as_public(): void
    {
        $page = $this->page();
        $this->routeTo($page, new \DateTimeImmutable('-1 day'));
        $page->getRoute()->setLiveUntil(new \DateTimeImmutable('-1 hour'));

        self::assertFalse($this->isPageHidden($page));
    }

    public function test_a_page_is_public_when_anything_below_it_is(): void
    {
        [$top, $middle, $sibling, $bottom] = [$this->page(), $this->page(), $this->page(), $this->page()];
        $middle->setParentPage($top);
        $sibling->setParentPage($top);
        $bottom->setParentPage($middle);
        self::assertTrue($this->isPageHidden($top));

        $this->routeTo($bottom, new \DateTimeImmutable());
        self::assertFalse($this->isPageHidden($top));
        self::assertTrue($this->isPageHidden($sibling));
    }

    public function test_a_page_is_public_through_page_data_using_or_below_it(): void
    {
        [$template, $parent] = [$this->page(), $this->page()];
        $using = $this->pageData($template);
        $below = $this->pageData($this->page());
        $below->setParentPage($parent);
        self::assertTrue($this->isPageHidden($template));
        self::assertTrue($this->isPageHidden($parent));

        $using->isReachableWithoutRoute = true;
        $this->routeTo($below, new \DateTimeImmutable());
        self::assertFalse($this->isPageHidden($template));
        self::assertFalse($this->isPageHidden($parent));
    }

    public function test_a_page_is_public_when_a_page_below_it_is_the_template_of_live_page_data(): void
    {
        [$top, $child] = [$this->page(), $this->page()];
        $child->setParentPage($top);
        $using = $this->pageData($child);
        self::assertTrue($this->isPageHidden($top));

        $this->routeTo($using, new \DateTimeImmutable());
        self::assertFalse($this->isPageHidden($top));
    }

    public function test_page_data_is_public_through_a_page_below_it(): void
    {
        $pageData = $this->pageData($this->page());
        $child = $this->page();
        $child->setParentPageData($pageData);
        $this->entityManager->flush();
        self::assertTrue($this->hiddenContentChecker()->isPageHidden($pageData));

        $child->isReachableWithoutRoute = true;
        $this->entityManager->flush();
        self::assertFalse($this->hiddenContentChecker()->isPageHidden($pageData));
    }

    public function test_a_loop_of_parents_ends(): void
    {
        [$a, $b] = [$this->page(), $this->page()];
        $this->entityManager->flush();
        $a->setParentPage($b);
        $b->setParentPage($a);

        self::assertTrue($this->isPageHidden($a));
    }

    public function test_a_group_is_hidden_only_when_every_owner_is(): void
    {
        $live = $this->page();
        $this->routeTo($live, new \DateTimeImmutable());
        $ownerless = $this->group('ownerless');
        $onLayout = $this->group('layout');
        $this->layout()->addComponentGroup($onLayout);
        $this->page()->addComponentGroup($onLayout);
        $hidden = $this->group('hidden');
        $this->page()->addComponentGroup($hidden);
        $shared = $this->group('shared');
        $this->page()->addComponentGroup($shared);
        $live->addComponentGroup($shared);
        [$inHidden, $inShared] = [new DummyComponent(), new DummyComponent()];
        $this->position($hidden, $inHidden);
        $this->position($shared, $inShared);
        $nestedHidden = $this->group('nested hidden');
        $inHidden->addComponentGroup($nestedHidden);
        $nestedLive = $this->group('nested live');
        $inShared->addComponentGroup($nestedLive);
        $this->entityManager->flush();
        $groups = [$ownerless, $onLayout, $hidden, $shared, $nestedHidden, $nestedLive];
        array_map($this->entityManager->refresh(...), $groups);

        self::assertSame([false, false, true, false, true, false], array_map($this->hiddenContentChecker()->isGroupHidden(...), $groups));
    }

    public function test_a_component_is_hidden_only_when_it_is_placed_and_every_place_is(): void
    {
        $group = $this->pageGroup();
        [$placed, $held, $unplaced] = [new DummyComponent(), new DummyComponent(), $this->persist(new DummyComponent())];
        $this->position($group, $placed);
        $this->position($group, $held);
        $holder = new DummyComponentWithRelations();
        $holder->photo = $held;
        $this->position($group, $holder);
        $inPageData = $this->persist(new DummyComponent());
        $this->pageData($this->page())->component = $inPageData;
        $inLivePageData = $this->persist(new DummyComponent());
        $livePageData = $this->pageData($this->page());
        $livePageData->component = $inLivePageData;
        $this->routeTo($livePageData, new \DateTimeImmutable());
        $this->entityManager->flush();

        self::assertSame(
            [true, false, false, true, false],
            array_map($this->hiddenContentChecker()->isComponentHidden(...), [$placed, $held, $unplaced, $inPageData, $inLivePageData]),
        );
    }

    public function test_a_draft_is_judged_by_its_published_component(): void
    {
        $published = new DummyPublishableComponent();
        $this->position($this->pageGroup(), $published);
        $draft = $this->persist((new DummyPublishableComponent())->setPublishedResource($published));
        $this->entityManager->flush();

        self::assertTrue($this->hiddenContentChecker()->isComponentHidden($draft));
    }

    private function isPageHidden(Page $page): bool
    {
        $this->entityManager->flush();

        return $this->hiddenContentChecker()->isPageHidden($page);
    }

    private function pageData(Page $template): PageDataWithComponent
    {
        $pageData = new PageDataWithComponent();
        $pageData->page = $template;

        return $this->persist($pageData);
    }
}
