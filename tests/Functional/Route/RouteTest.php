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

use PHPUnit\Framework\Attributes\DataProvider;
use Silverback\ApiComponentsBundle\Fixture\CwaFixtureBuilder;
use Silverback\ApiComponentsBundle\HttpCache\Warm\ModuleRequestHeaders;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Doctrine\QueryCountingMiddleware;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\PageData;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ApiRequestTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuthenticationTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\CacheTagsTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\CwaFixtureTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\JsonTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ManifestTrait;

final class RouteTest extends FunctionalTestCase
{
    use ApiRequestTrait;
    use AuthenticationTrait;
    use CacheTagsTrait;
    use CwaFixtureTrait;
    use JsonTrait;
    use ManifestTrait;
    use RouteSiteTrait;

    public function test_i_can_create_a_route(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $page = self::createPage();
        $route = self::createRouteWithPage('/other');

        self::requestJsonLd($client, 'POST', '/_/routes', ['path' => '/contact', 'name' => 'contact-page', 'page' => self::iriOf($page), 'redirect' => self::iriOf($route)]);

        self::assertResponseStatusCodeSame(201);
        self::assertJsonMatchesSchemaFile('route.schema.json');
    }

    public function test_i_cannot_create_a_route_anonymously(): void
    {
        $client = static::createClient();
        $page = self::createPage();
        $route = self::createRouteWithPage('/other');

        self::requestJsonLd($client, 'POST', '/_/routes', ['path' => '/contact', 'name' => 'contact-page', 'page' => self::iriOf($page), 'redirect' => self::iriOf($route)]);

        self::assertResponseStatusCodeSame(401);
    }

    public function test_a_route_cannot_be_created_without_a_page_page_data_or_redirect(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        self::createPage();
        self::createRouteWithPage('/other');

        self::requestJsonLd($client, 'POST', '/_/routes', ['path' => '/contact', 'name' => 'contact-page', 'page' => null, 'redirect' => null]);

        self::assertResponseStatusCodeSame(422);
        self::assertJsonMatchesSchemaFile('validation_errors_object.schema.json');
        self::assertJsonNodeSame('violations[0].message', 'Please specify either page, pageData or redirect.');
    }

    public function test_a_route_path_with_a_format_extension_resolves_to_the_correct_route(): void
    {
        $client = static::createClient();
        self::createRouteWithPage('/contact');

        self::requestJsonLd($client, 'GET', '/_/routes//contact.json');

        self::assertResponseStatusCodeSame(200);
        self::assertJsonNodeSame('path', '/contact');
    }

    public function test_a_route_created_without_a_leading_slash_is_automatically_prefixed(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $page = self::createPage();

        self::requestJsonLd($client, 'POST', '/_/routes', ['path' => 'contact', 'name' => 'contact-page', 'page' => self::iriOf($page)]);

        self::assertResponseStatusCodeSame(201);
        self::assertJsonNodeSame('path', '/contact');
    }

    public function test_i_can_delete_a_route(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $route = self::createRouteWithPage('/deletable');

        self::requestJsonLd($client, 'DELETE', self::iriOf($route));

        self::assertResponseStatusCodeSame(204);
    }

    public function test_i_can_delete_a_route_which_has_a_redirect(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $site = self::createRouteRedirectingThroughAMiddleRouteTo('/contact', '/contact-new');
        $iris = array_map(self::iriOf(...), [$site['final'], $site['route'], $site['middle']]);

        self::requestJsonLd($client, 'DELETE', $iris[0]);

        self::assertResponseStatusCodeSame(204);
        foreach ($iris as $iri) {
            self::assertResourceNotExists($iri);
        }
    }

    public function test_a_route_will_output_the_nested_redirect_routes_and_data_for_the_redirected_page(): void
    {
        $client = static::createClient();
        $site = self::createRouteRedirectingThroughAMiddleRouteTo('/contact', '/contact-new');

        self::requestJsonLd($client, 'GET', '/_/routes//contact');

        self::assertResponseStatusCodeSame(200);
        self::assertJsonMatchesSchemaFile('route.schema.json');
        self::assertJsonNodeSame('redirectPath', '/contact-new');
        self::assertJsonNodeSame('page', self::iriOf($site['page']));
    }

    public function test_a_redirecting_route_and_its_manifest_take_the_targets_page_at_a_fixed_number_of_queries_and_tags(): void
    {
        $client = static::createClient();
        $site = self::createRouteRedirectingThroughAMiddleRouteTo('/contact', '/contact-new');
        $page = self::iriOf($site['page']);

        QueryCountingMiddleware::reset();
        self::requestJsonLd($client, 'GET', '/_/routes//contact');
        self::assertResponseStatusCodeSame(200);
        self::assertSame(8, QueryCountingMiddleware::count());
        self::assertJsonNodeSame('page', $page);
        self::assertEqualsCanonicalizing([$page, self::iriOf($site['middle']), '/_/routes//contact'], self::responseCacheTags());

        QueryCountingMiddleware::reset();
        self::requestJsonLd($client, 'GET', '/_/resource_manifest//contact');
        self::assertResponseStatusCodeSame(200);
        self::assertSame(9, QueryCountingMiddleware::count());
        self::assertSame(['manifest:' . $page], self::responseCacheTags());
        self::assertSame([['iri' => '/_/routes//contact', 'children' => [['iri' => $page, 'children' => [['iri' => '/_/routes//contact-new', 'children' => []]]]]]], $client->getResponse()->toArray()['resource_iris']);
    }

    public function test_an_admin_sees_the_targets_page_among_a_redirecting_routes_associated_resources(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $site = self::createRouteRedirectingThroughAMiddleRouteTo('/contact', '/contact-new');

        self::requestJsonLd($client, 'GET', '/_/routes//contact');

        self::assertResponseStatusCodeSame(200);
        self::assertJsonNodeSame('associatedResources.page', 'route-page');
        self::assertJsonNodeSame('associatedResources.redirect', $site['middle']->getPath());
    }

    public function test_a_route_with_its_own_page_and_a_redirect_still_returns_the_page_iri(): void
    {
        $client = static::createClient();
        $site = self::createRouteWithPageAndRedirect('/parent', '/child');

        self::requestJsonLd($client, 'GET', '/_/routes//parent');

        self::assertResponseStatusCodeSame(200);
        self::assertJsonNodeSame('page', self::iriOf($site['page']));
    }

    public function test_a_route_with_its_own_page_data_and_a_redirect_still_returns_the_page_data_iri(): void
    {
        $client = static::createClient();
        $site = self::createRouteWithPageDataAndRedirect('/parent', '/child');

        self::requestJsonLd($client, 'GET', '/_/routes//parent');

        self::assertResponseStatusCodeSame(200);
        self::assertJsonNodeSame('pageData', self::iriOf($site['pageData']));
    }

    public function test_a_route_can_still_be_created_explicitly_for_a_nested_page_whose_parent_page_has_no_route(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $site = self::createRoutelessParentPageDataWithAnUnroutedChildPage();

        self::requestJsonLd($client, 'POST', '/_/routes', ['path' => '/2027', 'name' => 'conference-2027', 'page' => self::iriOf($site['childPage'])]);

        self::assertResponseStatusCodeSame(201);
        self::assertJsonNodeSame('path', '/2027');
    }

    public function test_i_update_a_route_path_and_a_new_redirect_is_created(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        self::createPageDataWithRoute('/original');

        self::requestJsonLd($client, 'PATCH', '/_/routes//original', ['path' => '/new']);

        self::assertResponseStatusCodeSame(200);
        self::assertJsonMatchesSchemaFile('route.schema.json');
        self::assertRouteRedirectsTo('/original', '/new');
    }

    public function test_patch_a_route_path_with_cascade_child_paths_updates_child_routes_and_creates_redirects(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $site = self::createPageDataNestedWithinRoute('/conference/programme', '/conference');

        self::requestJsonLd($client, 'PATCH', self::iriOf($site['parentRoute']), ['path' => '/new-conference', 'cascadeChildPaths' => true]);

        self::assertResponseStatusCodeSame(200);
        self::assertJsonNodeSame('path', '/new-conference');
        self::assertRouteRedirectsTo('/conference', '/new-conference');
        self::assertRouteRedirectsTo('/conference/programme', '/new-conference/programme');
    }

    public function test_patch_a_route_path_without_cascade_child_paths_does_not_cascade_to_children(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $site = self::createPageDataNestedWithinRoute('/conference/programme', '/conference');

        self::requestJsonLd($client, 'PATCH', self::iriOf($site['parentRoute']), ['path' => '/new-conference']);

        self::assertResponseStatusCodeSame(200);
        self::assertRouteDoesNotRedirect('/conference/programme');
    }

    public function test_patch_with_cascade_child_paths_but_path_unchanged_causes_no_cascade(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $site = self::createPageDataNestedWithinRoute('/conference/programme', '/conference');

        self::requestJsonLd($client, 'PATCH', self::iriOf($site['parentRoute']), ['path' => '/conference', 'cascadeChildPaths' => true]);

        self::assertResponseStatusCodeSame(200);
        self::assertRouteDoesNotRedirect('/conference/programme');
    }

    public function test_patch_with_cascade_child_paths_ignores_children_with_diverged_route_paths(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $site = self::createPageDataNestedWithinRoute('/talks', '/conference');

        self::requestJsonLd($client, 'PATCH', self::iriOf($site['parentRoute']), ['path' => '/new-conference', 'cascadeChildPaths' => true]);

        self::assertResponseStatusCodeSame(200);
        self::assertRouteDoesNotRedirect('/talks');
    }

    public function test_get_a_routes_children_returns_recursive_tree_with_path_and_iri_per_node(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $site = self::createPageDataNestedWithinRoute('/conference/programme', '/conference');

        self::requestJsonLd($client, 'GET', self::routeChildrenUrl($site['parentRoute']));

        self::assertResponseStatusCodeSame(200);
        self::assertJsonNodeCount('children', 1);
        self::assertJsonNodeSame('children[0].route', '/_/routes//conference/programme');
        self::assertJsonNodeSame('children[0].path', '/conference/programme');
        self::assertJsonNodeCount('children[0].children', 0);
    }

    public function test_get_children_for_a_leaf_route_returns_an_empty_children_array(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $site = self::createPageDataNestedWithinRoute('/conference/programme', '/conference');

        self::requestJsonLd($client, 'GET', self::routeChildrenUrl($site['route']));

        self::assertResponseStatusCodeSame(200);
        self::assertJsonNodeCount('children', 0);
    }

    public function test_get_a_routes_children_includes_routed_descendants_of_a_child_page_that_has_no_route(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $site = self::createPageDataNestedWithinAnUnroutedPageWithinRoute('/conference/2027/programme', '/conference');

        self::requestJsonLd($client, 'GET', self::routeChildrenUrl($site['grandparentRoute']));

        self::assertResponseStatusCodeSame(200);
        self::assertJsonNodeCount('children', 1);
        self::assertJsonNodeSame('children[0].route', '/_/routes//conference/2027/programme');
        self::assertJsonNodeSame('children[0].path', '/conference/2027/programme');
        self::assertJsonNodeCount('children[0].children', 0);
    }

    public function test_a_routes_children_are_ordered_by_path_among_those_found_through_unrouted_pages(): void
    {
        self::buildSite(static function (CwaFixtureBuilder $cwa): void {
            $cwa->layout('main', 'Primary');
            $cwa->page('template', 'Primary', 'main', isTemplate: true)->title('Template');
            $cwa->page('parent', 'Primary', 'main', route: '/parent')->title('Parent')->nested(static function (CwaFixtureBuilder $cwa): void {
                $cwa->page('d', 'Primary', 'main', route: '/parent/d')->title('D');
                $cwa->page('unrouted', 'Primary', 'main')->title('Unrouted')->withoutRoute()->nested(static function (CwaFixtureBuilder $cwa): void {
                    $cwa->page('e', 'Primary', 'main', route: '/parent/e')->title('E');
                    $cwa->page('a', 'Primary', 'main', route: '/parent/a')->title('A');
                });
                $cwa->page('b', 'Primary', 'main', route: '/parent/b')->title('B')->nested(static function (CwaFixtureBuilder $cwa): void {
                    $cwa->page('b2', 'Primary', 'main', route: '/parent/b/2')->title('B 2');
                    $cwa->page('b1', 'Primary', 'main', route: '/parent/b/1')->title('B 1');
                });
                $cwa->pageData(new PageData(), 'template', route: '/parent/c');
            });
        });
        $client = static::createClient();
        self::loginAsAdmin($client);

        $children = self::requestJsonLd($client, 'GET', '/_/route_children//parent')->toArray()['children'];

        self::assertSame(['/parent/a', '/parent/b', '/parent/c', '/parent/d', '/parent/e'], array_column($children, 'path'));
        self::assertSame(['/parent/b/1', '/parent/b/2'], array_column($children[1]['children'], 'path'));
    }

    public function test_the_redirects_of_a_route_are_ordered_by_path_at_every_level(): void
    {
        self::buildSite(static function (CwaFixtureBuilder $cwa): void {
            $cwa->layout('main', 'Primary');
            $cwa->page('page', 'Primary', 'main', route: '/page', routeName: 'page')->title('Page');
            foreach (['c', 'a', 'b'] as $name) {
                $cwa->redirect('/' . $name, to: 'page', name: $name);
            }
            foreach (['a3', 'a1', 'a2'] as $name) {
                $cwa->redirect('/' . $name, to: 'a');
            }
        });

        $redirects = self::requestJsonLd(static::createClient(), 'GET', '/_/route_redirects//page')->toArray()['redirectedFrom'];

        self::assertSame(['/a', '/b', '/c'], array_column($redirects, 'path'));
        self::assertSame(['/a1', '/a2', '/a3'], array_column($redirects[0]['redirectedFrom'], 'path'));
    }

    public function test_patch_with_cascade_child_paths_updates_routed_descendants_of_a_child_page_that_has_no_route(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $site = self::createPageDataNestedWithinAnUnroutedPageWithinRoute('/conference/2027/programme', '/conference');

        self::requestJsonLd($client, 'PATCH', self::iriOf($site['grandparentRoute']), ['path' => '/new-conference', 'cascadeChildPaths' => true]);

        self::assertResponseStatusCodeSame(200);
        self::assertRouteRedirectsTo('/conference', '/new-conference');
        self::assertRouteRedirectsTo('/conference/2027/programme', '/new-conference/2027/programme');
    }

    public function test_patch_with_cascade_child_paths_is_refused_and_changes_nothing_when_a_descendant_path_would_become_longer_than_the_path_column(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $childPath = '/conference/2027/' . str_repeat('a', 233);
        $site = self::createPageDataNestedWithinTwoRoutes($childPath, '/conference/2027', '/conference');

        self::requestJsonLd($client, 'PATCH', self::iriOf($site['grandparentRoute']), ['path' => '/new-conference-site', 'cascadeChildPaths' => true]);

        self::assertResponseStatusCodeSame(422);
        self::assertJsonNodeCount('violations', 1);
        self::assertJsonNodeSame('violations[0].propertyPath', 'path');
        self::assertStringContainsString($childPath, self::jsonNode('violations[0].message'));
        self::assertRouteCount(3);
        self::assertRouteDoesNotRedirect('/conference');
        self::assertRouteDoesNotRedirect('/conference/2027');
        self::assertRouteDoesNotRedirect($childPath);
    }

    public function test_patch_with_cascade_child_paths_succeeds_when_a_descendant_path_fills_the_path_column(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $characters = str_repeat('a', 233);
        $site = self::createPageDataNestedWithinTwoRoutes('/conference/2027/' . $characters, '/conference/2027', '/conference');

        self::requestJsonLd($client, 'PATCH', self::iriOf($site['grandparentRoute']), ['path' => '/new-conference1', 'cascadeChildPaths' => true]);

        self::assertResponseStatusCodeSame(200);
        self::assertRouteRedirectsTo('/conference/2027', '/new-conference1/2027');
        self::assertRouteRedirectsTo('/conference/2027/' . $characters, '/new-conference1/2027/' . $characters);
    }

    public function test_renaming_a_route_whose_path_fills_the_path_column_and_is_still_its_name_gives_the_redirect_a_name_that_fits_the_name_column(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $path = '/' . str_repeat('a', 254);
        $site = self::createPageDataWithRoute($path);

        self::requestJsonLd($client, 'PATCH', self::iriOf($site['route']), ['path' => '/new']);

        self::assertResponseStatusCodeSame(200);
        self::assertRouteRedirectsTo($path, '/new');
        self::assertRouteNamed($path, '/' . str_repeat('a', 252) . '-1');
    }

    public function test_a_redirect_name_shortened_to_fit_the_name_column_is_still_unique(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $path = '/' . str_repeat('a', 254);
        $site = self::createPageDataWithRoute($path);
        self::createRouteWithPage('/' . str_repeat('a', 252) . '-1');

        self::requestJsonLd($client, 'PATCH', self::iriOf($site['route']), ['path' => '/new']);

        self::assertResponseStatusCodeSame(200);
        self::assertRouteRedirectsTo($path, '/new');
        self::assertRouteNamed($path, '/' . str_repeat('a', 252) . '-2');
    }

    public function test_get_a_routes_children_terminates_when_an_unrouted_child_page_loops_back_to_it(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $route = self::createRoutedPageAndUnroutedPageWhichAreEachOthersParent('/cycle');

        self::requestJsonLd($client, 'GET', self::routeChildrenUrl($route));

        self::assertResponseStatusCodeSame(200);
        self::assertJsonNodeCount('children', 0);
    }

    public function test_patch_with_cascade_child_paths_terminates_when_an_unrouted_child_page_loops_back_to_it(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $route = self::createRoutedPageAndUnroutedPageWhichAreEachOthersParent('/cycle');

        self::requestJsonLd($client, 'PATCH', self::iriOf($route), ['path' => '/new-cycle', 'cascadeChildPaths' => true]);

        self::assertResponseStatusCodeSame(200);
        self::assertRouteRedirectsTo('/cycle', '/new-cycle');
    }

    public function test_patch_with_cascade_child_paths_to_a_path_under_its_own_path_terminates_when_an_unrouted_child_page_loops_back_to_it(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $route = self::createRoutedPageAndUnroutedPageWhichAreEachOthersParent('/cycle');

        self::requestJsonLd($client, 'PATCH', self::iriOf($route), ['path' => '/cycle/inner', 'cascadeChildPaths' => true]);

        self::assertResponseStatusCodeSame(200);
        self::assertJsonNodeSame('path', '/cycle/inner');
        self::assertRouteRedirectsTo('/cycle', '/cycle/inner');
    }

    public function test_anonymous_users_cannot_access_route_children(): void
    {
        $client = static::createClient();
        $site = self::createPageDataNestedWithinRoute('/conference/programme', '/conference');

        self::requestJsonLd($client, 'GET', self::routeChildrenUrl($site['parentRoute']));

        self::assertResponseStatusCodeSame(401);
    }

    public function test_i_can_get_all_the_redirects_for_a_route_in_a_single_request(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $site = self::createRouteRedirectingThroughAMiddleRouteTo('/redirect1', '/final-page');

        self::requestJsonLd($client, 'GET', self::routeRedirectsUrl($site['final']));

        self::assertResponseStatusCodeSame(200);
        self::assertJsonNodeSame('@id', '/_/routes//final-page');
        self::assertJsonNodeSame('path', '/final-page');
        self::assertJsonNodeExists('redirectedFrom[0]');
        self::assertJsonNodeExists('redirectedFrom[0].redirectedFrom');
        self::assertJsonNodeSame('redirectedFrom[0].redirectedFrom[0].path', '/redirect1');
    }

    public function test_if_i_delete_a_route_aware_resource_the_associated_routes_should_also_be_deleted(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $site = self::createPageDataWithRoute('/my-route');
        $pageDataIri = self::iriOf($site['pageData']);
        $routeIri = self::iriOf($site['route']);

        self::requestJsonLd($client, 'DELETE', $pageDataIri);

        self::assertResponseStatusCodeSame(204);
        self::assertResourceNotExists($pageDataIri);
        self::assertResourceNotExists($routeIri);
    }

    public function test_i_can_delete_a_draft_page_data_that_has_no_route(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $site = self::createPageDataWithRoute(null);
        $pageDataIri = self::iriOf($site['pageData']);

        self::requestJsonLd($client, 'DELETE', $pageDataIri);

        self::assertResponseStatusCodeSame(204);
        self::assertResourceNotExists($pageDataIri);
    }

    public function test_a_resource_with_a_relation_to_a_route_should_return_the_path_instead_of_the_iri(): void
    {
        $client = static::createClient();
        $site = self::createPageDataWithRoute('/my-route');

        self::requestJsonLd($client, 'GET', self::iriOf($site['pageData']));

        self::assertResponseStatusCodeSame(200);
        self::assertJsonNodeSame('route', '/_/routes//my-route');
    }

    public function test_the_manifest_includes_component_iris_resolved_from_page_data_property_positions(): void
    {
        $client = static::createClient();
        self::createPageDataWithRoute('/my-route');

        self::requestJsonLd($client, 'GET', '/_/resource_manifest//my-route');

        self::assertResponseStatusCodeSame(200);
        self::assertManifestDepthContainsIriMatching(0, '/\/component\/dummy_components\/[a-z0-9\-]+/');
    }

    public function test_the_manifest_includes_component_iris_from_allowed_components_restricted_page_data_property_positions_for_anonymous_users(): void
    {
        $client = static::createClient();
        self::createPageDataPropertyPositionWithAnAllowedComponentTypeInARestrictedGroup('/my-route');

        self::requestJsonLd($client, 'GET', '/_/resource_manifest//my-route');

        self::assertResponseStatusCodeSame(200);
        self::assertManifestDepthContainsIriMatching(0, '/\/component\/dummy_components\/[a-z0-9\-]+/');
    }

    public function test_the_manifest_for_a_nested_page_data_route_includes_parent_resource_iris_grouped_by_depth(): void
    {
        $client = static::createClient();
        self::createPageDataNestedWithinRoute('/conference/programme', '/conference');

        self::requestJsonLd($client, 'GET', '/_/resource_manifest//conference/programme');

        self::assertResponseStatusCodeSame(200);
        self::assertJsonNodeCount('resource_iris', 2);
        self::assertCount(3, self::manifestIrisAtDepth(0));
        self::assertCount(3, self::manifestIrisAtDepth(1));
        self::assertManifestDepthContains(0, '/_/routes//conference');
        self::assertManifestDepthContains(1, '/_/routes//conference/programme');
    }

    public function test_the_manifest_for_a_nested_page_route_includes_parent_resource_iris_grouped_by_depth(): void
    {
        $client = static::createClient();
        self::createPageNestedWithinRoute('/conference/programme', '/conference');

        self::requestJsonLd($client, 'GET', '/_/resource_manifest//conference/programme');

        self::assertResponseStatusCodeSame(200);
        self::assertJsonNodeCount('resource_iris', 2);
        self::assertCount(2, self::manifestIrisAtDepth(0));
        self::assertCount(2, self::manifestIrisAtDepth(1));
        self::assertManifestDepthContains(0, '/_/routes//conference');
        self::assertManifestDepthContains(1, '/_/routes//conference/programme');
    }

    public function test_i_can_get_a_manifest_of_all_unauthenticated_resources_that_should_be_loaded_for_a_route(): void
    {
        $client = static::createClient();
        self::createPageDataWithRoute('/my-route');

        self::requestJsonLd($client, 'GET', '/_/resource_manifest//my-route');

        self::assertResponseStatusCodeSame(200);
        self::assertJsonNodeCount('resource_iris', 1);
        self::assertSame('/_/routes//my-route', self::manifestRootIriAtDepth(0));
        self::assertManifestDepthContainsIriMatching(0, '/\/page_data\/page_data_with_components\/[a-z0-9\-]+/');
        self::assertManifestDepthContainsIriMatching(0, '/\/_\/pages\/[a-z0-9\-]+/');
        self::assertEveryManifestIriResolves();
    }

    public function test_the_manifest_of_a_redirecting_route_lists_only_iris_never_the_redirect_path(): void
    {
        $client = static::createClient();
        self::createRouteWithPageDataAndRedirect('/old', '/new');

        self::requestJsonLd($client, 'GET', '/_/resource_manifest//old');

        self::assertResponseStatusCodeSame(200);
        self::assertManifestDepthContainsNoIriMatching(0, '/^\/new$/');
        self::assertEveryManifestIriResolves();
    }

    public function test_i_can_get_a_manifest_of_all_authenticated_resources_that_should_be_loaded_for_a_route(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        self::createPageDataWithRoute('/my-route');

        self::requestJsonLd($client, 'GET', '/_/resource_manifest//my-route');

        self::assertResponseStatusCodeSame(200);
        self::assertJsonNodeCount('resource_iris', 1);
        self::assertSame('/_/routes//my-route', self::manifestRootIriAtDepth(0));
        self::assertManifestDepthContainsIriMatching(0, '/\/page_data\/page_data_with_components\/[a-z0-9\-]+/');
        self::assertManifestDepthContainsIriMatching(0, '/\/_\/pages\/[a-z0-9\-]+/');
    }

    public function test_a_draft_component_resolved_via_page_data_property_is_excluded_from_the_anonymous_manifest(): void
    {
        $client = static::createClient();
        self::createPageDataWithADraftComponentInAPageDataPropertyPosition('/my-route');

        self::requestJsonLd($client, 'GET', '/_/resource_manifest//my-route');

        self::assertResponseStatusCodeSame(200);
        self::assertManifestDepthContainsNoIriMatching(0, '/\/component\/dummy_publishable_components\/[a-z0-9\-]+/');
    }

    public function test_a_draft_component_resolved_via_page_data_property_is_included_in_the_admin_manifest(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        self::createPageDataWithADraftComponentInAPageDataPropertyPosition('/my-route');

        self::requestJsonLd($client, 'GET', '/_/resource_manifest//my-route');

        self::assertResponseStatusCodeSame(200);
        self::assertManifestDepthContainsIriMatching(0, '/\/component\/dummy_publishable_components\/[a-z0-9\-]+/');
    }

    public function test_when_i_create_a_redirect_route_the_cache_should_be_cleared_for_the_route_being_redirected_to(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $route = self::createRouteWithPage('/my-route');

        self::requestJsonLd($client, 'POST', '/_/routes', '{"name": "/redirect", "path": "/redirect", "redirect": "/_/routes//my-route"}');

        self::assertResponseStatusCodeSame(201);
        self::assertCacheTagPurged(self::iriOf($route));
    }

    public function test_when_i_delete_a_route_that_redirects_the_destination_route_should_be_cleared_from_the_cache(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $site = self::createRouteRedirectingThroughAMiddleRouteTo('/my-route', '/contact-new');
        $iris = array_map(self::iriOf(...), [$site['route'], $site['middle'], $site['final']]);

        self::requestJsonLd($client, 'DELETE', $iris[0]);

        self::assertResponseStatusCodeSame(204);
        foreach ($iris as $iri) {
            self::assertCacheTagPurged($iri);
        }
    }

    #[DataProvider('childrenAndRedirectsIds')]
    public function test_the_children_and_the_redirects_of_a_route_are_found_by_its_path_or_its_uuid(string $routePrefix, string $path, bool $byUuid): void
    {
        static::bootKernel(['routePrefix' => $routePrefix]);
        $client = static::createClient();
        self::loginAsAdmin($client);
        $site = self::createPageDataNestedWithinRoute('/nested/child', $path);
        $id = $byUuid ? $site['parentRoute']->getId()->toString() : $path;

        self::requestJsonLd($client, 'GET', $routePrefix . '/_/route_children/' . $id);
        self::assertResponseStatusCodeSame(200);
        self::assertJsonNodeSame('children[0].route', $routePrefix . '/_/routes//nested/child');

        self::requestJsonLd($client, 'GET', $routePrefix . '/_/route_redirects/' . $id);
        self::assertResponseStatusCodeSame(200);
        self::assertJsonNodeSame('@id', $routePrefix . '/_/routes/' . $path);
        self::assertJsonNodeSame('@type', 'Route');
        self::assertJsonNodeCount('redirectedFrom', 0);
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function childrenAndRedirectsIds(): iterable
    {
        foreach (['' => 'with no import prefix', '/_api' => 'under /_api'] as $routePrefix => $description) {
            yield 'the home page ' . $description => [$routePrefix, '/', false];
            yield 'a path ' . $description => [$routePrefix, '/contact', false];
            yield 'a uuid ' . $description => [$routePrefix, '/contact', true];
            yield 'a path ending in /redirects ' . $description => [$routePrefix, '/services/redirects', false];
            yield 'a path ending in /children ' . $description => [$routePrefix, '/services/children', false];
        }
    }

    public function test_the_redirects_response_is_tagged_with_the_iris_of_its_routes_and_not_with_its_own_url(): void
    {
        $client = static::createClient();
        $site = self::createRouteRedirectingThroughAMiddleRouteTo('/redirect1', '/final-page');

        self::requestJsonLd($client, 'GET', self::routeRedirectsUrl($site['final']));

        self::assertResponseStatusCodeSame(200);
        self::assertEqualsCanonicalizing([
            '/_/routes//final-page',
            '/_/routes//redirect1',
            self::iriOf($site['middle']),
            self::iriOf($site['page']),
        ], self::responseCacheTags());
    }

    #[DataProvider('pathsNamedLikeAnEndpoint')]
    public function test_a_live_route_whose_path_is_named_like_an_endpoint_is_read_anonymously_with_its_manifest(string $routePrefix, string $path): void
    {
        static::bootKernel(['routePrefix' => $routePrefix]);
        $client = static::createClient();
        $iri = self::iriOf(self::createRouteWithPage($path));
        self::assertSame($routePrefix . '/_/routes/' . $path, $iri);

        self::requestJsonLd($client, 'GET', $iri);
        self::assertResponseStatusCodeSame(200);
        self::assertJsonNodeSame('@id', $iri);
        self::assertJsonNodeSame('path', $path);
        self::assertResponseHasCacheTag($iri);

        self::requestJsonLd($client, 'GET', $routePrefix . '/_/resource_manifest/' . $path);
        self::assertResponseStatusCodeSame(200);
        self::assertSame($iri, self::manifestRootIriAtDepth(0));
        self::assertEveryManifestIriResolves();
    }

    #[DataProvider('pathsNamedLikeAnEndpoint')]
    public function test_a_draft_route_whose_path_is_named_like_an_endpoint_is_not_found_anonymously_and_read_by_an_admin(string $routePrefix, string $path): void
    {
        static::bootKernel(['routePrefix' => $routePrefix]);
        $client = static::createClient();
        $route = self::createRouteWithPage($path);
        self::setRouteLiveAt($path, null);

        foreach ([self::iriOf($route), self::routeRedirectsUrl($route), $routePrefix . '/_/resource_manifest/' . $path] as $url) {
            self::requestJsonLd($client, 'GET', $url);
            self::assertResponseStatusCodeSame(404, $url);
        }

        self::loginAsAdmin($client);
        self::requestJsonLd($client, 'GET', self::iriOf($route));
        self::assertResponseStatusCodeSame(200);
        self::assertJsonNodeSame('path', $path);
    }

    #[DataProvider('pathsNamedLikeAnEndpoint')]
    public function test_a_route_whose_path_is_named_like_an_endpoint_can_be_a_redirect_and_the_target_of_one(string $routePrefix, string $path): void
    {
        static::bootKernel(['routePrefix' => $routePrefix]);
        $client = static::createClient();
        self::loginAsAdmin($client);
        $targetIri = self::iriOf(self::createRouteWithPage('/target'));

        self::requestJsonLd($client, 'POST', $routePrefix . '/_/routes', ['path' => $path, 'name' => 'endpoint-like', 'redirect' => $targetIri]);
        self::assertResponseStatusCodeSame(201);
        $redirectIri = self::jsonNode('@id');
        self::assertSame($routePrefix . '/_/routes/' . $path, $redirectIri);

        self::requestJsonLd($client, 'POST', $routePrefix . '/_/routes', ['path' => '/from', 'name' => 'from', 'redirect' => $redirectIri]);
        self::assertResponseStatusCodeSame(201);
        self::assertRouteRedirectsTo('/from', $path);

        $client->getKernelBrowser()->getCookieJar()->clear();
        foreach ([$redirectIri, $routePrefix . '/_/routes//from'] as $iri) {
            self::requestJsonLd($client, 'GET', $iri);
            self::assertResponseStatusCodeSame(200);
            self::assertJsonNodeSame('redirectPath', '/target');
        }
    }

    #[DataProvider('pathsNamedLikeAnEndpoint')]
    public function test_a_route_whose_path_is_named_like_an_endpoint_is_patched_and_deleted_by_its_iri(string $routePrefix, string $path): void
    {
        static::bootKernel(['routePrefix' => $routePrefix]);
        $client = static::createClient();
        self::loginAsAdmin($client);
        $iri = self::iriOf(self::createRouteWithPage($path));

        self::requestJsonLd($client, 'PATCH', $iri, ['name' => 'renamed']);
        self::assertResponseStatusCodeSame(200);
        self::assertJsonNodeSame('@id', $iri);
        self::assertCacheTagPurged($iri);
        self::assertRouteNamed($path, 'renamed');

        self::requestJsonLd($client, 'DELETE', $iri);
        self::assertResponseStatusCodeSame(204);
        self::assertCacheTagPurged($iri);
        self::assertRouteCount(0);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function pathsNamedLikeAnEndpoint(): iterable
    {
        foreach (['' => 'with no import prefix', '/_api' => 'under /_api'] as $routePrefix => $description) {
            foreach (['/services/children', '/services/redirects', '/children', '/redirects', '/route_children/x', '/route_redirects/x', '/services/resource_manifest/x'] as $path) {
                yield $path . ' ' . $description => [$routePrefix, $path];
            }
        }
    }

    #[DataProvider('pathsWithPercentSigns')]
    public function test_the_iri_of_a_route_whose_path_holds_a_percent_sign_resolves_to_that_route(string $path, string $iri): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        self::assertSame($iri, self::iriOf(self::createRouteWithPage($path)));

        self::requestJsonLd($client, 'GET', $iri);
        self::assertResponseStatusCodeSame(200);
        self::assertJsonNodeSame('@id', $iri);
        self::assertJsonNodeSame('path', $path);

        self::requestJsonLd($client, 'POST', '/_/routes', ['path' => '/from', 'name' => 'from', 'redirect' => $iri]);
        self::assertResponseStatusCodeSame(201);
        self::assertRouteRedirectsTo('/from', $path);

        self::requestJsonLd($client, 'PATCH', $iri, ['name' => 'renamed']);
        self::assertResponseStatusCodeSame(200);
        self::assertCacheTagPurged($iri);
    }

    #[DataProvider('pathsWithPercentSigns')]
    public function test_a_dynamic_position_resolves_with_the_path_taken_from_the_iri_of_a_route_whose_path_holds_a_percent_sign(string $path, string $iri): void
    {
        $client = static::createClient();
        $site = self::createPageDataPropertyPositionWithAnAllowedComponentTypeInARestrictedGroup($path);

        self::requestJsonLd($client, 'GET', self::iriOf($site['position']), null, ['path' => substr($iri, \strlen('/_/routes/'))]);

        self::assertResponseStatusCodeSame(200);
        self::assertJsonNodeSame('component', self::iriOf($site['component']));
        self::assertResponseHasCacheTag($iri);
    }

    #[DataProvider('pathsWithOtherLetters')]
    public function test_a_dynamic_position_resolves_with_the_encoded_path_header_of_a_route_whose_iri_and_cache_tag_are_not_encoded(string $path): void
    {
        $client = static::createClient();
        $site = self::createPageDataPropertyPositionWithAnAllowedComponentTypeInARestrictedGroup($path);
        $iri = '/_/routes/' . $path;

        self::requestJsonLd($client, 'GET', self::iriOf($site['position']), null, ['path' => ModuleRequestHeaders::path($path)]);

        self::assertResponseStatusCodeSame(200);
        self::assertJsonNodeSame('component', self::iriOf($site['component']));
        self::assertResponseHasCacheTag($iri);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function pathsWithOtherLetters(): iterable
    {
        yield 'an accent' => ['/café'];
        yield 'letters whose UTF-8 bytes are control characters in Latin-1' => ['/łódź'];
        yield 'an emoji' => ['/🎉'];
        yield 'a percent sign before an accent' => ['/50%é'];
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function pathsWithPercentSigns(): iterable
    {
        yield 'an encoded space' => ['/a%20b', '/_/routes//a%2520b'];
        yield 'an encoded slash in lower case' => ['/a%2fb', '/_/routes//a%252fb'];
        yield 'an encoded percent sign' => ['/a%25b', '/_/routes//a%2525b'];
        yield 'a percent sign that encodes nothing' => ['/50%-off', '/_/routes//50%-off'];
        yield 'a percent sign before an encoded space' => ['/50%%20off', '/_/routes//50%%2520off'];
    }
}
