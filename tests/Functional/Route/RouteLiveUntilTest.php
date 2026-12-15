<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Functional\Route;

use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Doctrine\QueryCountingMiddleware;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ApiRequestTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuthenticationTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\CacheControlTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\JsonTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ManifestTrait;
use Symfony\Component\HttpFoundation\Request;

final class RouteLiveUntilTest extends FunctionalTestCase
{
    use ApiRequestTrait;
    use AuthenticationTrait;
    use CacheControlTrait;
    use JsonTrait;
    use ManifestTrait;
    use RouteSiteTrait;

    private const string PAST = '2000-01-01T00:00:00+00:00';

    private const string LATER_PAST = '2001-01-01T00:00:00+00:00';

    private const string FUTURE = '2999-01-01T00:00:00+00:00';

    private const string LATER_FUTURE = '2999-06-01T00:00:00+00:00';

    public function test_an_anonymous_user_cannot_resolve_a_route_whose_live_until_has_passed(): void
    {
        $client = static::createClient();
        self::createRouteWithPage('/offer');
        self::setRouteLiveUntil('/offer', new \DateTimeImmutable(self::PAST));

        self::requestJsonLd($client, 'GET', '/_/routes//offer');

        self::assertResponseStatusCodeSame(404);
    }

    public function test_an_anonymous_user_can_resolve_a_route_whose_live_until_is_in_the_future(): void
    {
        $client = static::createClient();
        self::createRouteWithPage('/offer');
        self::setRouteLiveUntil('/offer', new \DateTimeImmutable(self::FUTURE));

        self::requestJsonLd($client, 'GET', '/_/routes//offer');

        self::assertResponseStatusCodeSame(200);
    }

    public function test_an_authenticated_user_without_the_publishable_permission_cannot_resolve_an_ended_route(): void
    {
        $client = static::createClient();
        self::loginAsUser($client);
        self::createRouteWithPage('/offer');
        self::setRouteLiveUntil('/offer', new \DateTimeImmutable(self::PAST));

        self::requestJsonLd($client, 'GET', '/_/routes//offer');

        self::assertResponseStatusCodeSame(404);
    }

    public function test_an_admin_can_resolve_an_ended_route_and_see_its_live_until(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        self::createRouteWithPage('/offer');
        self::setRouteLiveUntil('/offer', new \DateTimeImmutable(self::PAST));

        self::requestJsonLd($client, 'GET', '/_/routes//offer');

        self::assertResponseStatusCodeSame(200);
        self::assertJsonNodeMatches('liveUntil', '/^2000-01-01/');
    }

    public function test_the_live_until_is_not_exposed_to_anonymous_users(): void
    {
        $client = static::createClient();
        $route = self::createRouteWithPage('/offer');
        self::setRouteLiveUntil('/offer', new \DateTimeImmutable(self::FUTURE));

        self::requestJsonLd($client, 'GET', '/_/routes//offer');
        self::assertResponseStatusCodeSame(200);
        self::assertJsonNodeNotExists('liveUntil');

        self::requestJsonLd($client, 'GET', self::routeRedirectsUrl($route));
        self::assertResponseStatusCodeSame(200);
        self::assertJsonNodeNotExists('liveUntil');
        self::assertJsonNodeNotExists('_metadata.effectiveLiveUntil');
    }

    public function test_a_route_with_no_go_live_date_and_an_end_date_in_the_future_is_still_not_live(): void
    {
        $client = static::createClient();
        self::createRouteWithPage('/offer');
        self::setRouteLiveAt('/offer', null);
        self::setRouteLiveUntil('/offer', new \DateTimeImmutable(self::FUTURE));

        self::requestJsonLd($client, 'GET', '/_/routes//offer');

        self::assertResponseStatusCodeSame(404);
    }

    public function test_a_routed_child_under_a_parent_whose_live_until_has_passed_is_not_live(): void
    {
        $client = static::createClient();
        $site = self::createPageDataNestedWithinRoute('/conference/programme', '/conference');
        self::setRouteLiveUntil('/conference', new \DateTimeImmutable(self::PAST));

        self::requestJsonLd($client, 'GET', '/_/routes//conference/programme');
        self::assertResponseStatusCodeSame(404);

        self::requestJsonLd($client, 'GET', '/_/resource_manifest//conference/programme');
        self::assertResponseStatusCodeSame(404);

        self::requestJsonLd($client, 'GET', self::iriOf($site['pageData']));
        self::assertResponseStatusCodeSame(401);
    }

    public function test_an_ended_ancestor_gates_a_child_through_an_unrouted_page(): void
    {
        $client = static::createClient();
        self::createPageDataNestedWithinAnUnroutedPageWithinRoute('/conference/programme', '/conference');
        self::setRouteLiveUntil('/conference', new \DateTimeImmutable(self::PAST));

        self::requestJsonLd($client, 'GET', '/_/routes//conference/programme');

        self::assertResponseStatusCodeSame(404);
        self::assertRouteNotLive('/conference/programme');
    }

    public function test_a_child_comes_back_when_its_parent_live_until_is_cleared(): void
    {
        $client = static::createClient();
        self::createPageDataNestedWithinRoute('/conference/programme', '/conference');
        self::setRouteLiveUntil('/conference', new \DateTimeImmutable(self::PAST));
        self::setRouteLiveUntil('/conference', null);

        self::requestJsonLd($client, 'GET', '/_/routes//conference/programme');

        self::assertResponseStatusCodeSame(200);
    }

    public function test_an_admin_sees_the_earliest_live_until_in_the_chain_as_the_effective_live_until(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $site = self::createPageDataNestedWithinRoute('/conference/programme', '/conference');
        self::setRouteLiveUntil('/conference', new \DateTimeImmutable(self::FUTURE));
        self::setRouteLiveUntil('/conference/programme', new \DateTimeImmutable(self::LATER_FUTURE));

        self::requestJsonLd($client, 'GET', self::routeRedirectsUrl($site['route']));

        self::assertResponseStatusCodeSame(200);
        self::assertJsonNodeMatches('liveUntil', '/^2999-06-01/');
        self::assertJsonNodeMatches('_metadata.effectiveLiveUntil', '/^2999-01-01/');
    }

    public function test_the_effective_live_until_is_absent_when_no_route_in_the_chain_sets_one(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $site = self::createPageDataNestedWithinRoute('/conference/programme', '/conference');

        self::requestJsonLd($client, 'GET', self::routeRedirectsUrl($site['route']));

        self::assertResponseStatusCodeSame(200);
        self::assertJsonNodeExists('_metadata.effectiveLiveAt');
        self::assertJsonNodeNotExists('_metadata.effectiveLiveUntil');
    }

    public function test_an_ended_route_and_a_route_below_an_ended_route_are_left_out_of_the_anonymous_route_collection(): void
    {
        $client = static::createClient();
        self::createPageDataNestedWithinRoute('/conference/programme', '/conference');
        self::createRouteWithPage('/about');
        self::setRouteLiveUntil('/conference', new \DateTimeImmutable(self::PAST));

        self::requestJsonLd($client, 'GET', '/_/routes?itemsPerPage=1');

        self::assertResponseStatusCodeSame(200);
        self::assertJsonNodeSame('totalItems', 1);
        self::assertJsonNodeSame('member[0].path', '/about');
    }

    public function test_an_admin_still_lists_ended_routes(): void
    {
        $client = static::createClient();
        self::loginAsSuperAdmin($client);
        self::createPageDataNestedWithinRoute('/conference/programme', '/conference');
        self::setRouteLiveUntil('/conference', new \DateTimeImmutable(self::PAST));

        self::requestJsonLd($client, 'GET', '/_/routes?itemsPerPage=10');

        self::assertResponseStatusCodeSame(200);
        self::assertJsonNodeSame('totalItems', 2);
    }

    public function test_pages_whose_routes_have_ended_are_left_out_of_the_anonymous_page_collection(): void
    {
        $client = static::createClient();
        self::createPageNestedWithinRoute('/conference/programme', '/conference');
        self::setRouteLiveUntil('/conference', new \DateTimeImmutable(self::PAST));

        self::requestJsonLd($client, 'GET', '/_/pages');

        self::assertResponseStatusCodeSame(200);
        self::assertJsonNodeNotExists('member[0]');
    }

    public function test_page_data_whose_routes_have_ended_is_left_out_of_the_anonymous_page_data_collection(): void
    {
        $client = static::createClient();
        self::createPageDataNestedWithinRoute('/conference/programme', '/conference');
        self::setRouteLiveUntil('/conference', new \DateTimeImmutable(self::PAST));

        self::requestJsonLd($client, 'GET', '/page_data/page_datas');

        self::assertResponseStatusCodeSame(200);
        self::assertJsonNodeNotExists('member[0]');
    }

    public function test_an_admin_still_lists_pages_whose_routes_have_ended(): void
    {
        $client = static::createClient();
        self::loginAsSuperAdmin($client);
        self::createPageNestedWithinRoute('/conference/programme', '/conference');
        self::setRouteLiveUntil('/conference', new \DateTimeImmutable(self::PAST));

        self::requestJsonLd($client, 'GET', '/_/pages');

        self::assertResponseStatusCodeSame(200);
        self::assertJsonNodeExists('member[1]');
    }

    public function test_a_component_reachable_only_via_an_ended_route_is_not_publicly_readable(): void
    {
        $client = static::createClient();
        $site = self::createComponentInRoute('/offer');
        self::setRouteLiveUntil('/offer', new \DateTimeImmutable(self::PAST));

        self::requestJsonLd($client, 'GET', self::iriOf($site['component']));

        self::assertResponseStatusCodeSame(401);
    }

    public function test_a_route_redirecting_to_an_ended_route_reports_the_redirect_path_but_not_the_ended_page(): void
    {
        $client = static::createClient();
        self::createRouteRedirectingThroughAMiddleRouteTo('/old', '/offer');
        self::setRouteLiveUntil('/offer', new \DateTimeImmutable(self::PAST));

        self::requestJsonLd($client, 'GET', '/_/routes//old');

        self::assertResponseStatusCodeSame(200);
        self::assertJsonNodeSame('redirectPath', '/offer');
        self::assertJsonNodeNotExists('page');
    }

    public function test_an_ended_route_is_pruned_from_a_live_routes_redirect_tree_for_anonymous_users(): void
    {
        $client = static::createClient();
        $site = self::createRouteRedirectingThroughAMiddleRouteTo('/old', '/offer');
        self::setRouteLiveUntil('/old', new \DateTimeImmutable(self::PAST));

        self::requestJsonLd($client, 'GET', self::routeRedirectsUrl($site['final']));

        self::assertResponseStatusCodeSame(200);
        self::assertJsonNodeNotExists('redirectedFrom[0].redirectedFrom[0]');
    }

    public function test_a_redirect_route_whose_own_live_until_has_passed_is_not_live(): void
    {
        $client = static::createClient();
        self::createRouteRedirectingThroughAMiddleRouteTo('/old', '/offer');
        self::setRouteLiveUntil('/old', new \DateTimeImmutable(self::PAST));

        self::requestJsonLd($client, 'GET', '/_/routes//old');

        self::assertResponseStatusCodeSame(404);
    }

    public function test_an_admin_can_end_a_route_by_patching_a_live_until_in_the_past(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $route = self::createRouteWithPage('/offer');

        self::requestJsonLd($client, 'PATCH', self::iriOf($route), ['liveAt' => self::PAST, 'liveUntil' => self::LATER_PAST]);

        self::assertResponseStatusCodeSame(200);
        self::assertRouteNotLive('/offer');
    }

    public function test_a_live_until_before_or_at_the_live_at_is_refused(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $route = self::createRouteWithPage('/offer');

        foreach ([self::PAST, self::LATER_PAST] as $liveUntil) {
            self::requestJsonLd($client, 'PATCH', self::iriOf($route), ['liveAt' => self::LATER_PAST, 'liveUntil' => $liveUntil]);

            self::assertResponseStatusCodeSame(422);
            self::assertJsonNodeSame('violations[0].propertyPath', 'liveUntil');
        }
    }

    public function test_a_live_until_with_no_live_at_or_cleared_is_accepted(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $route = self::createRouteWithPage('/offer');

        self::requestJsonLd($client, 'PATCH', self::iriOf($route), ['liveAt' => null, 'liveUntil' => self::PAST]);
        self::assertResponseStatusCodeSame(200);

        self::requestJsonLd($client, 'PATCH', self::iriOf($route), ['liveUntil' => null]);
        self::assertResponseStatusCodeSame(200);
        self::assertJsonNodeNotExists('liveUntil');
    }

    public function test_a_route_created_with_only_a_live_until_is_live_until_then(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $page = self::createValidPageWithAComponentGroup();

        self::requestJsonLd($client, 'POST', '/_/routes', ['path' => '/offer', 'name' => 'offer', 'page' => self::iriOf($page), 'liveUntil' => self::FUTURE]);

        self::assertResponseStatusCodeSame(201);
        self::assertJsonNodeMatches('liveUntil', '/^2999-01-01/');
        self::assertRouteLive('/offer');
    }

    public function test_the_anonymous_route_collection_is_cached_until_the_next_live_until(): void
    {
        $client = static::createClient();
        self::createRouteWithPage('/offer');
        self::setRouteLiveUntil('/offer', new \DateTimeImmutable('+120 seconds'));
        self::persistAndFlush(self::newRoute('/later')->setLiveAt(new \DateTimeImmutable('+1200 seconds')));

        self::requestJsonLd($client, 'GET', '/_/routes');

        self::assertResponseStatusCodeSame(200);
        self::assertSharedMaxAgeAtMost(120);
        self::assertSharedMaxAgeAtLeast(100);
    }

    public function test_the_anonymous_route_collection_is_cached_until_a_go_live_before_the_next_live_until(): void
    {
        $client = static::createClient();
        self::createRouteWithPage('/offer');
        self::setRouteLiveUntil('/offer', new \DateTimeImmutable('+1200 seconds'));
        self::persistAndFlush(self::newRoute('/sooner')->setLiveAt(new \DateTimeImmutable('+120 seconds')));

        self::requestJsonLd($client, 'GET', '/_/routes');

        self::assertResponseStatusCodeSame(200);
        self::assertSharedMaxAgeAtMost(120);
        self::assertSharedMaxAgeAtLeast(100);
    }

    public function test_every_response_for_a_page_that_stops_being_live_expires_then(): void
    {
        $client = static::createClient();
        $site = self::createPageDataNestedWithinRoute('/conference/programme', '/conference');
        $component = self::createComponentInRoute('/offer')['component'];
        self::setRouteLiveUntil('/conference', new \DateTimeImmutable('+120 seconds'));
        self::setRouteLiveUntil('/offer', new \DateTimeImmutable('+120 seconds'));

        foreach (['/_/routes//conference/programme', '/_/resource_manifest//conference/programme', self::iriOf($site['pageData']), '/_/routes//offer', self::iriOf($component)] as $url) {
            self::requestJsonLd($client, 'GET', $url);

            self::assertResponseStatusCodeSame(200, $url);
            self::assertSharedMaxAgeAtMost(120);
            self::assertSharedMaxAgeAtLeast(100);
            self::assertExpiresInSecondsBetween(100, 120);
        }
    }

    public function test_a_component_on_a_page_that_stays_live_is_not_given_an_expiry(): void
    {
        $client = static::createClient();
        $component = self::createComponentInRoute('/about')['component'];
        self::createRouteWithPage('/offer');
        self::setRouteLiveUntil('/offer', new \DateTimeImmutable('+120 seconds'));

        self::requestJsonLd($client, 'GET', self::iriOf($component));

        self::assertResponseStatusCodeSame(200);
        self::assertNull(self::getClient()->getResponse()->getExpires());
        self::assertSharedMaxAgeAtLeast(600);
    }

    public function test_an_admin_response_is_given_no_expiry_for_a_live_until(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $component = self::createComponentInRoute('/offer')['component'];
        self::setRouteLiveUntil('/offer', new \DateTimeImmutable('+120 seconds'));

        self::requestJsonLd($client, 'GET', self::iriOf($component));

        self::assertResponseStatusCodeSame(200);
        self::assertNull(self::getClient()->getResponse()->getExpires());
    }

    public function test_a_live_until_costs_no_query_on_a_component_read(): void
    {
        $client = static::createClient();
        $component = self::iriOf(self::createComponentInRoute('/offer')['component']);
        QueryCountingMiddleware::reset();
        self::requestJsonLd($client, 'GET', $component);
        self::assertResponseStatusCodeSame(200);
        $withoutLiveUntil = QueryCountingMiddleware::count();

        self::setRouteLiveUntil('/offer', new \DateTimeImmutable('+120 seconds'));
        QueryCountingMiddleware::reset();
        self::requestJsonLd($client, 'GET', $component);

        self::assertResponseStatusCodeSame(200);
        self::assertExpiresInSecondsBetween(100, 120);
        self::assertSame($withoutLiveUntil, QueryCountingMiddleware::count());
    }

    public function test_a_live_until_costs_no_query_on_a_route_read(): void
    {
        $client = static::createClient();
        self::createRouteWithPage('/offer');
        QueryCountingMiddleware::reset();
        self::requestJsonLd($client, 'GET', '/_/routes//offer');
        self::assertResponseStatusCodeSame(200);
        $withoutLiveUntil = QueryCountingMiddleware::count();

        self::setRouteLiveUntil('/offer', new \DateTimeImmutable('+120 seconds'));
        QueryCountingMiddleware::reset();
        self::requestJsonLd($client, 'GET', '/_/routes//offer');

        self::assertResponseStatusCodeSame(200);
        self::assertSharedMaxAgeAtMost(120);
        self::assertSame($withoutLiveUntil, QueryCountingMiddleware::count());
    }

    public function test_an_expiry_recorded_for_one_request_never_reaches_the_next_through_the_same_kernel(): void
    {
        static::bootKernel();
        $component = self::iriOf(self::createComponentInRoute('/offer')['component']);
        self::createRouteWithPage('/about');
        self::setRouteLiveUntil('/offer', new \DateTimeImmutable('+120 seconds'));
        $kernel = static::$kernel;
        $request = static fn (string $url): Request => Request::create($url, 'GET', server: ['HTTP_ACCEPT' => 'application/ld+json']);

        $capped = $kernel->handle($request($component));
        $kernel->getContainer()->get('services_resetter')->reset();
        $next = $kernel->handle($request('/_/routes//about'));

        self::assertSame(200, $capped->getStatusCode());
        self::assertNotNull($capped->getExpires());
        self::assertSame(200, $next->getStatusCode());
        self::assertNull($next->getExpires());
    }
}
