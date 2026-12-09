<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Helper\Route;

use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractPage;
use Silverback\ApiComponentsBundle\Entity\Core\Page;
use Silverback\ApiComponentsBundle\Entity\Core\Route;
use Silverback\ApiComponentsBundle\Helper\Route\RouteLiveResolver;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\PageData;

class RouteLiveResolverTest extends TestCase
{
    private RouteLiveResolver $resolver;

    protected function setUp(): void
    {
        $this->resolver = new RouteLiveResolver();
    }

    public function test_a_route_without_a_page_resolves_to_its_own_live_at(): void
    {
        $liveAt = new \DateTimeImmutable('2020-01-01T00:00:00+00:00');
        $route = $this->createRoute($liveAt);

        self::assertEquals($liveAt, $this->resolver->resolveEffectiveLiveAt($route));
    }

    public function test_a_route_with_a_null_live_at_resolves_to_null(): void
    {
        $route = $this->createRoute(null);

        self::assertNull($this->resolver->resolveEffectiveLiveAt($route));
    }

    public function test_a_route_under_an_unrouted_parent_page_resolves_to_its_own_live_at(): void
    {
        $liveAt = new \DateTimeImmutable('2020-01-01T00:00:00+00:00');
        $parentPage = $this->createPage();
        $childPage = $this->createPage();
        $childPage->setParentPage($parentPage);
        $route = $this->createRoute($liveAt, $childPage);

        self::assertEquals($liveAt, $this->resolver->resolveEffectiveLiveAt($route));
    }

    public function test_a_route_under_a_draft_parent_route_resolves_to_null(): void
    {
        $parentPage = $this->createPage();
        $this->createRoute(null, $parentPage);

        $childPage = $this->createPage();
        $childPage->setParentPage($parentPage);
        $childRoute = $this->createRoute(new \DateTimeImmutable('2020-01-01T00:00:00+00:00'), $childPage);

        self::assertNull($this->resolver->resolveEffectiveLiveAt($childRoute));
    }

    public function test_the_latest_date_in_the_chain_wins_when_the_parent_is_later(): void
    {
        $parentLiveAt = new \DateTimeImmutable('2999-01-01T00:00:00+00:00');
        $parentPage = $this->createPage();
        $this->createRoute($parentLiveAt, $parentPage);

        $childPage = $this->createPage();
        $childPage->setParentPage($parentPage);
        $childRoute = $this->createRoute(new \DateTimeImmutable('2000-01-01T00:00:00+00:00'), $childPage);

        self::assertEquals($parentLiveAt, $this->resolver->resolveEffectiveLiveAt($childRoute));
    }

    public function test_the_latest_date_in_the_chain_wins_when_the_child_is_later(): void
    {
        $childLiveAt = new \DateTimeImmutable('2999-01-01T00:00:00+00:00');
        $parentPage = $this->createPage();
        $this->createRoute(new \DateTimeImmutable('2000-01-01T00:00:00+00:00'), $parentPage);

        $childPage = $this->createPage();
        $childPage->setParentPage($parentPage);
        $childRoute = $this->createRoute($childLiveAt, $childPage);

        self::assertEquals($childLiveAt, $this->resolver->resolveEffectiveLiveAt($childRoute));
    }

    public function test_an_unrouted_ancestor_is_skipped_and_the_walk_continues_to_a_routed_grandparent(): void
    {
        $grandParentLiveAt = new \DateTimeImmutable('2999-01-01T00:00:00+00:00');
        $grandParentPage = $this->createPage();
        $this->createRoute($grandParentLiveAt, $grandParentPage);

        $unroutedParent = $this->createPage();
        $unroutedParent->setParentPage($grandParentPage);

        $childPage = $this->createPage();
        $childPage->setParentPage($unroutedParent);
        $childRoute = $this->createRoute(new \DateTimeImmutable('2000-01-01T00:00:00+00:00'), $childPage);

        self::assertEquals($grandParentLiveAt, $this->resolver->resolveEffectiveLiveAt($childRoute));
    }

    public function test_a_circular_parent_chain_terminates(): void
    {
        $liveAt = new \DateTimeImmutable('2020-01-01T00:00:00+00:00');
        $pageA = $this->createPage();
        $pageB = $this->createPage();
        $pageA->setParentPage($pageB);
        $pageB->setParentPage($pageA);
        $route = $this->createRoute($liveAt, $pageA);

        self::assertEquals($liveAt, $this->resolver->resolveEffectiveLiveAt($route));
    }

    public function test_is_live_resolves_the_effective_date(): void
    {
        $route = new Route();

        $route->setLiveAt(new \DateTimeImmutable('2000-01-01T00:00:00+00:00'));
        self::assertTrue($this->resolver->isLive($route));

        $route->setLiveAt(new \DateTimeImmutable('2999-01-01T00:00:00+00:00'));
        self::assertFalse($this->resolver->isLive($route));

        $route->setLiveAt(null);
        self::assertFalse($this->resolver->isLive($route));
    }

    public function test_is_live_follows_an_ancestor_which_is_not_yet_live(): void
    {
        $parent = $this->createPage();
        $child = $this->createPage();
        $child->setParentPage($parent);

        $parentRoute = $this->createRoute(new \DateTimeImmutable('2999-01-01T00:00:00+00:00'), $parent);
        $parent->setRoute($parentRoute);

        $route = $this->createRoute(new \DateTimeImmutable('2000-01-01T00:00:00+00:00'), $child);

        self::assertFalse($this->resolver->isLive($route));
    }

    public function test_a_resolved_answer_is_recomputed_when_the_route_own_date_changes(): void
    {
        $route = new Route();

        $route->setLiveAt(new \DateTimeImmutable('2000-01-01T00:00:00+00:00'));
        self::assertTrue($this->resolver->isLive($route));

        $route->setLiveAt(new \DateTimeImmutable('2999-01-01T00:00:00+00:00'));
        self::assertFalse($this->resolver->isLive($route));
    }

    public function test_a_resolved_answer_is_reused_within_the_request_when_an_ancestor_changes(): void
    {
        $parent = $this->createPage();
        $child = $this->createPage();
        $child->setParentPage($parent);
        $parentRoute = $this->createRoute(new \DateTimeImmutable('2000-01-01T00:00:00+00:00'), $parent);
        $route = $this->createRoute(new \DateTimeImmutable('2001-01-01T00:00:00+00:00'), $child);

        self::assertTrue($this->resolver->isLive($route));
        $parentRoute->setLiveAt(null);

        self::assertTrue($this->resolver->isLive($route));
        self::assertFalse((new RouteLiveResolver())->isLive($route));
    }

    public function test_a_reused_answer_is_the_effective_date_not_the_route_own_date(): void
    {
        $parent = $this->createPage();
        $child = $this->createPage();
        $child->setParentPage($parent);
        $this->createRoute(new \DateTimeImmutable('2999-01-01T00:00:00+00:00'), $parent);
        $route = $this->createRoute(new \DateTimeImmutable('2001-01-01T00:00:00+00:00'), $child);

        self::assertEquals(new \DateTimeImmutable('2999-01-01T00:00:00+00:00'), $this->resolver->resolveEffectiveLiveAt($route));
        self::assertEquals(new \DateTimeImmutable('2999-01-01T00:00:00+00:00'), $this->resolver->resolveEffectiveLiveAt($route));
    }

    public function test_a_resolved_answer_is_reused_when_the_route_own_date_is_replaced_by_an_equal_date(): void
    {
        $parent = $this->createPage();
        $child = $this->createPage();
        $child->setParentPage($parent);
        $parentRoute = $this->createRoute(new \DateTimeImmutable('2000-01-01T00:00:00+00:00'), $parent);
        $route = $this->createRoute(new \DateTimeImmutable('2001-01-01T00:00:00+00:00'), $child);

        self::assertEquals(new \DateTimeImmutable('2001-01-01T00:00:00+00:00'), $this->resolver->resolveEffectiveLiveAt($route));
        $parentRoute->setLiveAt(new \DateTimeImmutable('2999-01-01T00:00:00+00:00'));
        $route->setLiveAt(new \DateTimeImmutable('2001-01-01T00:00:00+00:00'));

        self::assertEquals(new \DateTimeImmutable('2001-01-01T00:00:00+00:00'), $this->resolver->resolveEffectiveLiveAt($route));
    }

    public function test_a_resolved_answer_is_recomputed_when_the_route_own_date_changes_to_the_previous_effective_date(): void
    {
        $parent = $this->createPage();
        $child = $this->createPage();
        $child->setParentPage($parent);
        $parentRoute = $this->createRoute(new \DateTimeImmutable('2999-01-01T00:00:00+00:00'), $parent);
        $route = $this->createRoute(new \DateTimeImmutable('2001-01-01T00:00:00+00:00'), $child);

        self::assertEquals(new \DateTimeImmutable('2999-01-01T00:00:00+00:00'), $this->resolver->resolveEffectiveLiveAt($route));
        $parentRoute->setLiveAt(null);
        $route->setLiveAt(new \DateTimeImmutable('2999-01-01T00:00:00+00:00'));

        self::assertNull($this->resolver->resolveEffectiveLiveAt($route));
    }

    public function test_a_route_resolved_for_an_explicit_page_walks_that_page_and_is_not_memoised(): void
    {
        $draftParent = $this->createPage();
        $this->createRoute(null, $draftParent);
        $explicitPage = $this->createPage();
        $explicitPage->setParentPage($draftParent);
        $liveAt = new \DateTimeImmutable('2000-01-01T00:00:00+00:00');
        $route = $this->createRoute($liveAt, $this->createPage());

        self::assertNull($this->resolver->resolveEffectiveLiveAt($route, $explicitPage));
        self::assertEquals($liveAt, $this->resolver->resolveEffectiveLiveAt($route));
    }

    public function test_a_memoised_answer_for_a_route_is_not_used_for_an_explicit_page(): void
    {
        $draftParent = $this->createPage();
        $this->createRoute(null, $draftParent);
        $explicitPage = $this->createPage();
        $explicitPage->setParentPage($draftParent);
        $liveAt = new \DateTimeImmutable('2000-01-01T00:00:00+00:00');
        $route = $this->createRoute($liveAt, $this->createPage());

        self::assertEquals($liveAt, $this->resolver->resolveEffectiveLiveAt($route));
        self::assertNull($this->resolver->resolveEffectiveLiveAt($route, $explicitPage));
    }

    public function test_a_draft_route_stays_draft_under_a_live_parent_route(): void
    {
        $parent = $this->createPage();
        $this->createRoute(new \DateTimeImmutable('2000-01-01T00:00:00+00:00'), $parent);
        $child = $this->createPage();
        $child->setParentPage($parent);
        $route = $this->createRoute(null, $child);

        self::assertNull($this->resolver->resolveEffectiveLiveAt($route));
    }

    public function test_a_route_for_page_data_follows_the_page_data_parent_chain(): void
    {
        $parent = $this->createPage();
        $this->createRoute(new \DateTimeImmutable('2999-01-01T00:00:00+00:00'), $parent);
        $pageData = new PageData();
        $this->assignId($pageData);
        $pageData->setParentPage($parent);
        $route = new Route();
        $route->setLiveAt(new \DateTimeImmutable('2000-01-01T00:00:00+00:00'));
        $route->setPageData($pageData);

        self::assertEquals(new \DateTimeImmutable('2999-01-01T00:00:00+00:00'), $this->resolver->resolveEffectiveLiveAt($route));
    }

    public function test_a_route_under_a_routed_parent_page_data_inherits_its_date(): void
    {
        $parentPageData = new PageData();
        $this->assignId($parentPageData);
        $parentRoute = new Route();
        $parentRoute->setLiveAt(new \DateTimeImmutable('2999-01-01T00:00:00+00:00'));
        $parentRoute->setPageData($parentPageData);
        $child = $this->createPage();
        $child->setParentPageData($parentPageData);
        $route = $this->createRoute(new \DateTimeImmutable('2000-01-01T00:00:00+00:00'), $child);

        self::assertEquals(new \DateTimeImmutable('2999-01-01T00:00:00+00:00'), $this->resolver->resolveEffectiveLiveAt($route));
    }

    public function test_a_route_on_unsaved_pages_resolves_through_their_parents(): void
    {
        $parent = new Page();
        $this->createRoute(new \DateTimeImmutable('2999-01-01T00:00:00+00:00'), $parent);
        $child = new Page();
        $child->setParentPage($parent);
        $route = $this->createRoute(new \DateTimeImmutable('2000-01-01T00:00:00+00:00'), $child);

        self::assertEquals(new \DateTimeImmutable('2999-01-01T00:00:00+00:00'), $this->resolver->resolveEffectiveLiveAt($route));
    }

    public function test_a_route_on_an_unsaved_page_with_no_parent_resolves_to_its_own_date(): void
    {
        $liveAt = new \DateTimeImmutable('2000-01-01T00:00:00+00:00');
        $route = $this->createRoute($liveAt, new Page());

        self::assertEquals($liveAt, $this->resolver->resolveEffectiveLiveAt($route));
    }

    public function test_a_route_whose_live_until_has_passed_is_not_live(): void
    {
        $route = $this->createRoute(new \DateTimeImmutable('2000-01-01T00:00:00+00:00'));
        $route->setLiveUntil(new \DateTimeImmutable('2001-01-01T00:00:00+00:00'));

        self::assertFalse($this->resolver->isLive($route));
    }

    public function test_a_route_whose_live_until_is_in_the_future_is_live(): void
    {
        $route = $this->createRoute(new \DateTimeImmutable('2000-01-01T00:00:00+00:00'));
        $route->setLiveUntil(new \DateTimeImmutable('2999-01-01T00:00:00+00:00'));

        self::assertTrue($this->resolver->isLive($route));
    }

    public function test_a_route_with_no_live_until_in_its_chain_has_no_effective_live_until(): void
    {
        $parent = $this->createPage();
        $this->createRoute(new \DateTimeImmutable('2000-01-01T00:00:00+00:00'), $parent);
        $child = $this->createPage();
        $child->setParentPage($parent);
        $route = $this->createRoute(new \DateTimeImmutable('2000-01-01T00:00:00+00:00'), $child);

        self::assertNull($this->resolver->resolveEffectiveLiveUntil($route));
    }

    public function test_the_earliest_live_until_in_the_chain_wins_across_an_unrouted_ancestor(): void
    {
        $grandParent = $this->createPage();
        $this->createRoute(new \DateTimeImmutable('2000-01-01T00:00:00+00:00'), $grandParent)->setLiveUntil(new \DateTimeImmutable('2999-01-01T00:00:00+00:00'));
        $unroutedParent = $this->createPage();
        $unroutedParent->setParentPage($grandParent);
        $child = $this->createPage();
        $child->setParentPage($unroutedParent);
        $route = $this->createRoute(new \DateTimeImmutable('2000-01-01T00:00:00+00:00'), $child);
        $route->setLiveUntil(new \DateTimeImmutable('2999-06-01T00:00:00+00:00'));

        self::assertEquals(new \DateTimeImmutable('2999-01-01T00:00:00+00:00'), $this->resolver->resolveEffectiveLiveUntil($route));
    }

    public function test_the_route_own_live_until_wins_when_it_is_earlier_than_its_parent(): void
    {
        $parent = $this->createPage();
        $this->createRoute(new \DateTimeImmutable('2000-01-01T00:00:00+00:00'), $parent)->setLiveUntil(new \DateTimeImmutable('2999-06-01T00:00:00+00:00'));
        $child = $this->createPage();
        $child->setParentPage($parent);
        $route = $this->createRoute(new \DateTimeImmutable('2000-01-01T00:00:00+00:00'), $child);
        $route->setLiveUntil(new \DateTimeImmutable('2999-01-01T00:00:00+00:00'));

        self::assertEquals(new \DateTimeImmutable('2999-01-01T00:00:00+00:00'), $this->resolver->resolveEffectiveLiveUntil($route));
    }

    public function test_a_route_under_a_parent_whose_live_until_has_passed_is_not_live(): void
    {
        $parent = $this->createPage();
        $this->createRoute(new \DateTimeImmutable('2000-01-01T00:00:00+00:00'), $parent)->setLiveUntil(new \DateTimeImmutable('2001-01-01T00:00:00+00:00'));
        $child = $this->createPage();
        $child->setParentPage($parent);
        $route = $this->createRoute(new \DateTimeImmutable('2000-01-01T00:00:00+00:00'), $child);

        self::assertFalse($this->resolver->isLive($route));
    }

    public function test_the_effective_live_until_is_resolved_whatever_the_live_at(): void
    {
        $parent = $this->createPage();
        $this->createRoute(null, $parent)->setLiveUntil(new \DateTimeImmutable('2999-01-01T00:00:00+00:00'));
        $child = $this->createPage();
        $child->setParentPage($parent);
        $route = $this->createRoute(null, $child);

        self::assertEquals(new \DateTimeImmutable('2999-01-01T00:00:00+00:00'), $this->resolver->resolveEffectiveLiveUntil($route));
    }

    public function test_a_memoised_answer_is_recomputed_when_the_route_own_live_until_changes(): void
    {
        $route = $this->createRoute(new \DateTimeImmutable('2000-01-01T00:00:00+00:00'));
        self::assertTrue($this->resolver->isLive($route));

        $route->setLiveUntil(new \DateTimeImmutable('2001-01-01T00:00:00+00:00'));

        self::assertFalse($this->resolver->isLive($route));
        self::assertEquals(new \DateTimeImmutable('2001-01-01T00:00:00+00:00'), $this->resolver->resolveEffectiveLiveUntil($route));
    }

    public function test_the_earliest_live_until_of_the_live_routes_it_was_asked_about_is_remembered(): void
    {
        $later = $this->createRoute(new \DateTimeImmutable('2000-01-01T00:00:00+00:00'))->setLiveUntil(new \DateTimeImmutable('2999-06-01T00:00:00+00:00'));
        $sooner = $this->createRoute(new \DateTimeImmutable('2000-01-01T00:00:00+00:00'))->setLiveUntil(new \DateTimeImmutable('2999-01-01T00:00:00+00:00'));
        $expired = $this->createRoute(new \DateTimeImmutable('2000-01-01T00:00:00+00:00'))->setLiveUntil(new \DateTimeImmutable('2001-01-01T00:00:00+00:00'));
        $open = $this->createRoute(new \DateTimeImmutable('2000-01-01T00:00:00+00:00'));
        self::assertNull($this->resolver->getNextLiveUntil());

        $this->resolver->isLive($later);
        $this->resolver->isLive($expired);
        $this->resolver->isLive($open);
        self::assertEquals(new \DateTimeImmutable('2999-06-01T00:00:00+00:00'), $this->resolver->getNextLiveUntil());

        $this->resolver->isLive($sooner);
        $this->resolver->isLive($later);
        self::assertEquals(new \DateTimeImmutable('2999-01-01T00:00:00+00:00'), $this->resolver->getNextLiveUntil());
    }

    public function test_a_route_that_is_not_live_yet_leaves_no_live_until_to_remember(): void
    {
        $route = $this->createRoute(new \DateTimeImmutable('2999-01-01T00:00:00+00:00'))->setLiveUntil(new \DateTimeImmutable('2999-06-01T00:00:00+00:00'));

        self::assertFalse($this->resolver->isLive($route));
        self::assertNull($this->resolver->getNextLiveUntil());
    }

    public function test_reset_forgets_the_remembered_live_until_and_the_memo(): void
    {
        $parent = $this->createPage();
        $parentRoute = $this->createRoute(new \DateTimeImmutable('2000-01-01T00:00:00+00:00'), $parent);
        $child = $this->createPage();
        $child->setParentPage($parent);
        $route = $this->createRoute(new \DateTimeImmutable('2000-01-01T00:00:00+00:00'), $child)->setLiveUntil(new \DateTimeImmutable('2999-01-01T00:00:00+00:00'));
        self::assertTrue($this->resolver->isLive($route));
        $parentRoute->setLiveAt(null);

        $this->resolver->reset();

        self::assertNull($this->resolver->getNextLiveUntil());
        self::assertFalse($this->resolver->isLive($route));
        self::assertNull($this->resolver->getNextLiveUntil());
    }

    private function createPage(): Page
    {
        $page = new Page();
        $this->assignId($page);

        return $page;
    }

    private function createRoute(?\DateTimeImmutable $liveAt, ?Page $page = null): Route
    {
        $route = new Route();
        $route->setLiveAt($liveAt);
        if ($page) {
            $route->setPage($page);
        }

        return $route;
    }

    private function assignId(AbstractPage $page): void
    {
        $property = new \ReflectionProperty($page, 'id');
        $property->setValue($page, Uuid::uuid4());
    }
}
