<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Functional\Security;

use Cwa\ApiBundle\Entity\Component\Collection;
use Cwa\ApiBundle\Entity\Core\AbstractComponent;
use Cwa\ApiBundle\Entity\Core\Page;
use Cwa\ApiBundle\Fixture\CwaFixtureBuilder;
use Cwa\ApiBundle\Tests\Functional\FunctionalTestCase;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Doctrine\QueryCountingMiddleware;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyComponent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyComponentWithRelations;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyPublishableComponent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\PageDataWithComponent;
use Cwa\ApiBundle\Tests\Functional\Trait\ApiRequestTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\AuthenticationTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\CwaFixtureTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\ResourceTrait;
use PHPUnit\Framework\Attributes\DataProvider;

final class RouteReachabilityTest extends FunctionalTestCase
{
    use ApiRequestTrait;
    use AuthenticationTrait;
    use CwaFixtureTrait;
    use ResourceTrait;

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function providePageData(): iterable
    {
        yield 'live' => ['live', 200];
        yield 'not live' => ['draft', 401];
        yield 'behind route security' => ['restricted', 401];
        yield 'without a route' => ['unrouted', 401];
    }

    #[DataProvider('providePageData')]
    public function test_a_component_at_any_depth_of_a_container_only_page_data_holds_follows_that_page_data(string $pageData, int $status): void
    {
        [$container, $child, $grandchild] = [new DummyComponent(), new DummyComponent(), new DummyComponent()];
        self::buildSite(static function (CwaFixtureBuilder $cwa) use ($container, $child, $grandchild, $pageData): void {
            $cwa->component($container)->group('outer')->add($child);
            $cwa->component($child)->group('inner')->add($grandchild);
            self::holdInPageData($cwa, $pageData, $container);
        });

        self::assertSame([$status, $status, $status], self::anonymousStatuses($container, $child, $grandchild));
    }

    public function test_a_caller_satisfying_route_security_and_an_admin_read_what_the_container_holds(): void
    {
        [$container, $child] = [new DummyComponent(), new DummyComponent()];
        self::buildSite(static function (CwaFixtureBuilder $cwa) use ($container, $child): void {
            $cwa->component($container)->group('outer')->add($child);
            self::holdInPageData($cwa, 'restricted', $container);
        });
        $childIri = self::iriOf($child);
        $client = static::createClient();

        self::loginAsUser($client);
        self::assertSame(200, self::requestJsonLd($client, 'GET', $childIri)->getStatusCode());

        self::loginWithRoles($client, ['ROLE_ADMIN'], 'admin', 'admin@example.com');
        self::assertSame(200, self::requestJsonLd($client, 'GET', $childIri)->getStatusCode());
    }

    public function test_a_component_in_two_containers_is_readable_when_one_of_them_is_live(): void
    {
        [$draft, $live, $child] = [new DummyComponent(), new DummyComponent(), new DummyComponent()];
        self::buildSite(static function (CwaFixtureBuilder $cwa) use ($draft, $live, $child): void {
            $cwa->component($draft)->group('draft')->add($child);
            $cwa->component($live)->group('live')->add($child);
            self::holdInPageData($cwa, 'draft', $draft);
            self::holdInPageData($cwa, 'live', $live);
        });

        self::assertSame([401, 200, 200], self::anonymousStatuses($draft, $live, $child));
    }

    public function test_a_component_on_a_draft_page_is_readable_inside_a_container_live_page_data_holds(): void
    {
        [$container, $child] = [new DummyComponent(), new DummyComponent()];
        self::buildSite(static function (CwaFixtureBuilder $cwa) use ($container, $child): void {
            $cwa->component($container)->group('live')->add($child);
            self::holdInPageData($cwa, 'live', $container);
            $cwa->page('draft-page', 'Primary', 'main', route: '/draft-page')->title('Draft')->liveAt(null)->group('main')->add($child);
        });

        self::assertSame([200], self::anonymousStatuses($child));
    }

    public function test_a_container_and_what_it_holds_stay_public_in_no_page_and_in_a_cycle(): void
    {
        [$container, $child, $one, $two] = [new DummyComponent(), new DummyComponent(), new DummyComponent(), new DummyComponent()];
        self::buildSite(static function (CwaFixtureBuilder $cwa) use ($container, $child, $one, $two): void {
            $cwa->component($container)->group('outer')->add($child);
            $cwa->component($one)->group('one')->add($two);
            $cwa->component($two)->group('two')->add($one);
        });

        self::assertSame([200, 200, 200], self::anonymousStatuses($container, $child, $one));
    }

    #[DataProvider('providePageData')]
    public function test_a_component_in_a_container_with_a_draft_follows_the_page_data_holding_the_published_container(string $pageData, int $status): void
    {
        $container = new DummyPublishableComponent();
        $container->setPublishedAt(new \DateTime('-1 day'));
        $container->reference = 'published';
        $draft = new DummyPublishableComponent();
        $draft->reference = 'draft';
        $child = new DummyComponent();
        self::buildSite(static function (CwaFixtureBuilder $cwa) use ($container, $draft, $child, $pageData): void {
            $cwa->component($container)->draft($draft)->group('nested')->add($child);
            self::holdInPageData($cwa, $pageData, $container);
        });

        self::assertSame([$status], self::anonymousStatuses($child));
    }

    /**
     * @return iterable<string, array{?string, int}>
     */
    public static function provideContainerPublicationDates(): iterable
    {
        yield 'never published' => [null, 401];
        yield 'scheduled' => ['+1 day', 401];
        yield 'published' => ['-1 day', 200];
    }

    #[DataProvider('provideContainerPublicationDates')]
    public function test_what_a_publishable_container_on_a_live_page_holds_at_any_depth_is_as_public_as_the_container(?string $publishedAt, int $status): void
    {
        $container = self::newPublishable($publishedAt, 'container');
        $child = new DummyComponent();
        $publishedChild = self::newPublishable('-1 day', 'published child');
        $grandchild = new DummyComponent();
        self::buildSite(static function (CwaFixtureBuilder $cwa) use ($container, $child, $publishedChild, $grandchild): void {
            $cwa->component($container)->group('outer')->add($child)->add($publishedChild);
            $cwa->component($child)->group('inner')->add($grandchild);
            $cwa->layout('main', 'Primary');
            $cwa->page('live', 'Primary', 'main', route: '/live')->title('Live')->group('main')->add($container);
        });

        self::assertSame([$status, $status, $status], self::anonymousStatuses($child, $publishedChild, $grandchild));
    }

    #[DataProvider('provideContainerPublicationDates')]
    public function test_what_a_publishable_container_holds_through_an_association_is_as_public_as_the_container(?string $publishedAt, int $status): void
    {
        $holder = self::newHolder();
        $holder->setPublishedAt(null === $publishedAt ? null : new \DateTime($publishedAt));
        $held = self::newHolder();
        $holder->hold('photo', $held);
        self::buildSite(static function (CwaFixtureBuilder $cwa) use ($holder): void {
            $cwa->layout('main', 'Primary');
            $cwa->page('live', 'Primary', 'main', route: '/live')->title('Live')->group('main')->add($holder);
        });

        self::assertSame([$status], self::anonymousStatuses($held));
    }

    public function test_what_the_draft_of_a_published_container_holds_follows_the_published_container(): void
    {
        $container = self::newPublishable('-1 day', 'published');
        $draft = self::newPublishable(null, 'draft');
        $child = new DummyComponent();
        self::buildSite(static function (CwaFixtureBuilder $cwa) use ($container, $draft, $child): void {
            $cwa->component($container)->draft($draft)->group('nested')->add($child);
            $cwa->layout('main', 'Primary');
            $cwa->page('live', 'Primary', 'main', route: '/live')->title('Live')->group('main')->add($container);
        });

        self::assertSame([200], self::anonymousStatuses($child));
    }

    public function test_a_component_also_placed_on_a_live_page_stays_public_inside_a_container_that_is_not_published(): void
    {
        $container = self::newPublishable(null, 'container');
        $child = new DummyComponent();
        self::buildSite(static function (CwaFixtureBuilder $cwa) use ($container, $child): void {
            $cwa->component($container)->group('outer')->add($child);
            $cwa->layout('main', 'Primary');
            $cwa->page('live', 'Primary', 'main', route: '/live')->title('Live')->group('main')->add($container);
            $cwa->page('other', 'Primary', 'main', route: '/other')->title('Other')->group('main')->add($child);
        });

        self::assertSame([200], self::anonymousStatuses($child));
    }

    public function test_the_refusal_of_what_a_scheduled_container_holds_is_never_stored_by_a_shared_cache_so_nothing_needs_purging_at_its_go_live(): void
    {
        $container = self::newPublishable('+1 day', 'container');
        $child = new DummyComponent();
        self::buildSite(static function (CwaFixtureBuilder $cwa) use ($container, $child): void {
            $cwa->component($container)->group('outer')->add($child);
            $cwa->layout('main', 'Primary');
            $cwa->page('live', 'Primary', 'main', route: '/live')->title('Live')->group('main')->add($container);
        });
        $childIri = self::iriOf($child);
        static::rebootKernel();

        $response = self::requestJsonLd(static::createClient(), 'GET', $childIri);

        self::assertSame(401, $response->getStatusCode());
        self::assertStringContainsString('private', $response->getHeaders(false)['cache-control'][0]);
    }

    public function test_an_editor_and_an_admin_read_what_a_container_that_is_not_published_holds(): void
    {
        $container = self::newPublishable(null, 'container');
        $child = new DummyComponent();
        self::buildSite(static function (CwaFixtureBuilder $cwa) use ($container, $child): void {
            $cwa->component($container)->group('outer')->add($child);
            $cwa->layout('main', 'Primary');
            $cwa->page('live', 'Primary', 'main', route: '/live')->title('Live')->group('main')->add($container);
        });
        $childIri = self::iriOf($child);
        $client = static::createClient();

        self::loginWithRoles($client, ['ROLE_CMS_EDITOR'], 'editor', 'editor@example.com');
        self::assertSame(200, self::requestJsonLd($client, 'GET', $childIri)->getStatusCode());

        self::loginWithRoles($client, ['ROLE_ADMIN'], 'admin', 'admin@example.com');
        self::assertSame(200, self::requestJsonLd($client, 'GET', $childIri)->getStatusCode());
    }

    /**
     * @return iterable<string, array{string, string, int}>
     */
    public static function provideRelations(): iterable
    {
        foreach (['photo', 'photos', 'sides'] as $relation) {
            foreach (self::providePageData() as $name => [$pageData, $status]) {
                yield \sprintf('%s, page data %s', $relation, $name) => [$relation, $pageData, $status];
            }
        }
    }

    #[DataProvider('provideRelations')]
    public function test_a_component_placed_nowhere_follows_the_component_whose_association_holds_it(string $relation, string $pageData, int $status): void
    {
        [$container, $holder, $held, $inside] = [new DummyComponent(), self::newHolder(), self::newHolder(), new DummyComponent()];
        $holder->hold($relation, $held);
        self::buildSite(static function (CwaFixtureBuilder $cwa) use ($container, $holder, $held, $inside, $pageData): void {
            $cwa->component($held)->group('held')->add($inside);
            $cwa->component($container)->group('outer')->add($holder);
            self::holdInPageData($cwa, $pageData, $container);
        });

        self::assertSame([$status, $status], self::anonymousStatuses($held, $inside));
    }

    public function test_an_association_never_opens_a_component_placed_on_a_page_that_is_not_live(): void
    {
        [$holder, $held] = [self::newHolder(), self::newHolder()];
        $holder->hold('photo', $held);
        self::buildSite(static function (CwaFixtureBuilder $cwa) use ($holder, $held): void {
            $cwa->layout('main', 'Primary');
            $cwa->page('live', 'Primary', 'main', route: '/live')->title('Live')->group('main')->add($holder);
            $cwa->page('draft', 'Primary', 'main', route: '/draft')->title('Draft')->liveAt(null)->group('main')->add($held);
        });

        self::assertSame([200, 401], self::anonymousStatuses($holder, $held));
    }

    public function test_reading_a_component_takes_the_same_queries_however_many_containers_hold_it(): void
    {
        $countQueries = static function (int $containers): int {
            $child = new DummyComponent();
            self::buildSite(static function (CwaFixtureBuilder $cwa) use ($containers, $child): void {
                for ($i = 0; $i < $containers; ++$i) {
                    $container = new DummyComponent();
                    $middle = new DummyComponent();
                    $cwa->component($container)->group('outer')->add($middle);
                    $cwa->component($middle)->group('inner')->add($child);
                    if (0 === $i) {
                        self::holdInPageData($cwa, 'draft', $container, '-' . $containers);
                    }
                }
            });
            $iri = self::iriOf($child);
            static::rebootKernel();
            $client = static::createClient();
            QueryCountingMiddleware::reset();
            self::assertSame(401, self::requestJsonLd($client, 'GET', $iri)->getStatusCode());

            return QueryCountingMiddleware::count();
        };
        $countQueries(1);

        self::assertSame($countQueries(2), $countQueries(12));
    }

    public function test_page_and_page_data_lists_and_collection_components_hold_what_the_caller_may_read(): void
    {
        $collection = (new Collection())->setResourceIri('/page_data/page_data_with_components');
        self::buildSite(static function (CwaFixtureBuilder $cwa) use ($collection): void {
            self::holdInPageData($cwa, 'live', null);
            self::holdInPageData($cwa, 'restricted', null);
            $cwa->page('open', 'Primary', 'main', route: '/open')->title('Open')->group('main')->add($collection);
            $cwa->page('members', 'Primary', 'main', route: '/user-area/members')->title('Members');
        });
        $collectionIri = self::iriOf($collection);
        $client = static::createClient();

        self::assertSame(['Open'], self::titles(self::requestJsonLd($client, 'GET', '/_/pages')->toArray()));
        self::assertSame(['live'], self::titles(self::requestJsonLd($client, 'GET', '/page_data/page_data_with_components')->toArray()));
        self::assertSame(1, self::requestJsonLd($client, 'GET', $collectionIri)->toArray()['collection']['totalItems']);

        self::loginAsUser($client);
        self::assertSame(['Members', 'Open'], self::titles(self::requestJsonLd($client, 'GET', '/_/pages')->toArray()));
        $response = self::requestJsonLd($client, 'GET', '/page_data/page_data_with_components');
        self::assertSame(['live', 'restricted'], self::titles($response->toArray()));
        self::assertStringContainsString('no-store', $response->getHeaders()['cache-control'][0]);
        self::assertStringContainsString('private', $response->getHeaders()['cache-control'][0]);
        self::assertSame(2, self::requestJsonLd($client, 'GET', $collectionIri)->toArray()['collection']['totalItems']);
    }

    public function test_every_routed_page_and_page_data_is_listed_exactly_when_its_item_is_readable(): void
    {
        self::buildSite(static function (CwaFixtureBuilder $cwa): void {
            $cwa->layout('main', 'Primary');
            $cwa->page('open-child', 'Primary', 'main', route: '/user-area/a')->title('Open child')->nested(static function (CwaFixtureBuilder $cwa): void {
                $cwa->page('unrouted', 'Primary', 'main')->title('Unrouted')->withoutRoute()->nested(static function (CwaFixtureBuilder $cwa): void {
                    $cwa->page('child', 'Primary', 'main', route: '/child')->title('Child');
                });
            });
            $cwa->page('draft-child', 'Primary', 'main', route: '/user-area/b')->title('Draft child')->nested(static function (CwaFixtureBuilder $cwa): void {
                $cwa->page('draft', 'Primary', 'main', route: '/draft')->title('Draft')->liveAt(null)->nested(static function (CwaFixtureBuilder $cwa): void {
                    $cwa->page('gated', 'Primary', 'main', route: '/gated')->title('Gated');
                });
            });
            $cwa->page('template', 'Primary', 'main', route: '/user-area/template', isTemplate: true)->title('Template of open page data');
            $cwa->page('other-template', 'Primary', 'main', route: '/user-area/other', isTemplate: true)->title('Template of restricted page data');
            $cwa->page('flagged-template', 'Primary', 'main', route: '/user-area/flagged', isTemplate: true)->title('Template of flagged page data');
            $cwa->page('held-back-template', 'Primary', 'main', route: '/user-area/held-back', isTemplate: true)->title('Template of held back page data');
            $cwa->page('routeless-template', 'Primary', 'main', route: '/user-area/routeless', isTemplate: true)->title('Template of routeless page data');
            $cwa->page('flagged-below-template', 'Primary', 'main', route: '/user-area/flagged-below', isTemplate: true)->title('Template of page data above a flagged page');
            $cwa->pageData(self::newFlaggedPageData('Flagged'), 'flagged-template')->withoutRoute();
            $cwa->pageData(self::newPageData('Routeless', null), 'routeless-template')->withoutRoute();
            $cwa->page('restricted', 'Primary', 'main', route: '/user-area/restricted')->title('Restricted page')->nested(static function (CwaFixtureBuilder $cwa): void {
                $cwa->pageData(self::newFlaggedPageData('Held back'), 'held-back-template')->withoutRoute();
            });
            $cwa->pageData(self::newPageData('Above a flagged page', null), 'flagged-below-template')->withoutRoute()->nested(static function (CwaFixtureBuilder $cwa): void {
                $cwa->page('flagged-page', 'Primary', 'main')->title('Flagged page')->withoutRoute()->reachableWithoutRoute();
            });
            $cwa->pageData(self::newPageData('Open', null), 'template', route: '/open');
            $cwa->pageData(self::newPageData('Restricted', null), 'other-template', route: '/user-area/data');
            $cwa->pageData(self::newPageData('Restricted parent', null), 'template', route: '/user-area/parent')->nested(static function (CwaFixtureBuilder $cwa): void {
                $cwa->page('data-child', 'Primary', 'main', route: '/data-child')->title('Data child');
            });
        });
        $iris = [];
        foreach ([Page::class, PageDataWithComponent::class] as $class) {
            foreach (static::getEntityManager()->getRepository($class)->findAll() as $page) {
                if (null !== $page->getRoute()) {
                    $iris[$page->getTitle()] = self::iriOf($page);
                }
            }
        }
        $client = static::createClient();
        $readable = array_keys(array_filter($iris, static fn (string $iri): bool => 200 === self::requestJsonLd($client, 'GET', $iri)->getStatusCode()));
        sort($readable);

        $listed = [...self::titles(self::requestJsonLd($client, 'GET', '/_/pages')->toArray()), ...self::titles(self::requestJsonLd($client, 'GET', '/page_data/page_data_with_components')->toArray())];
        sort($listed);

        self::assertSame(['Child', 'Data child', 'Open', 'Open child', 'Template of flagged page data', 'Template of open page data', 'Template of page data above a flagged page'], $readable);
        self::assertSame($readable, $listed);
    }

    public function test_a_redirect_to_a_restricted_route_names_its_page_only_to_a_caller_who_may_read_it(): void
    {
        self::buildSite(static function (CwaFixtureBuilder $cwa): void {
            self::holdInPageData($cwa, 'restricted', new DummyComponent());
            $cwa->redirect('/old', to: 'restricted');
        });
        $client = static::createClient();

        $route = self::requestJsonLd($client, 'GET', '/_/routes//old')->toArray();
        self::assertSame('/user-area/restricted', $route['redirectPath']);
        self::assertArrayNotHasKey('pageData', $route);
        self::assertStringNotContainsString('page_data', self::requestJsonLd($client, 'GET', '/_/resource_manifest//old')->getContent());

        self::loginAsUser($client);
        self::assertArrayHasKey('pageData', self::requestJsonLd($client, 'GET', '/_/routes//old')->toArray());
        self::assertStringContainsString('page_data', self::requestJsonLd($client, 'GET', '/_/resource_manifest//old')->getContent());
    }

    public function test_the_redirects_of_a_route_leave_out_a_restricted_one(): void
    {
        self::buildSite(static function (CwaFixtureBuilder $cwa): void {
            $cwa->layout('main', 'Primary');
            $cwa->page('page', 'Primary', 'main', route: '/page', routeName: 'page')->title('Page');
            $cwa->redirect('/old', to: 'page');
            $cwa->redirect('/user-area/old', to: 'page');
        });

        self::assertSame(['/old'], array_column(self::requestJsonLd(static::createClient(), 'GET', '/_/route_redirects//page')->toArray()['redirectedFrom'], 'path'));
    }

    private static function newPublishable(?string $publishedAt, string $reference): DummyPublishableComponent
    {
        $component = new DummyPublishableComponent();
        $component->reference = $reference;
        $component->setPublishedAt(null === $publishedAt ? null : new \DateTime($publishedAt));

        return $component;
    }

    private static function newHolder(): DummyComponentWithRelations
    {
        $holder = new DummyComponentWithRelations();
        $holder->setPublishedAt(new \DateTime('-1 day'));

        return $holder;
    }

    private static function newFlaggedPageData(string $title): PageDataWithComponent
    {
        $pageData = self::newPageData($title, null);
        $pageData->isReachableWithoutRoute = true;

        return $pageData;
    }

    private static function newPageData(string $title, ?AbstractComponent $component): PageDataWithComponent
    {
        $pageData = new PageDataWithComponent();
        $pageData->setTitle($title);
        $pageData->component = $component instanceof DummyComponent ? $component : null;
        $pageData->publishableComponent = $component instanceof DummyPublishableComponent ? $component : null;

        return $pageData;
    }

    private static function holdInPageData(CwaFixtureBuilder $cwa, string $state, ?AbstractComponent $component, string $suffix = ''): void
    {
        $cwa->layout('main', 'Primary');
        $cwa->page('template', 'Primary', 'main', isTemplate: true);
        $name = $state . $suffix;
        $pageData = self::newPageData($state, $component);
        if ('unrouted' === $state) {
            $cwa->pageData($pageData, 'template')->withoutRoute();

            return;
        }
        $builder = $cwa->pageData($pageData, 'template', route: ('restricted' === $state ? '/user-area/' : '/') . $name, routeName: $name);
        if ('draft' === $state) {
            $builder->liveAt(null);
        }
    }

    /**
     * @return list<int>
     */
    private static function anonymousStatuses(AbstractComponent ...$components): array
    {
        $iris = array_map(self::iriOf(...), array_values($components));
        static::rebootKernel();
        $client = static::createClient();

        return array_map(static fn (string $iri): int => self::requestJsonLd($client, 'GET', $iri)->getStatusCode(), $iris);
    }

    /**
     * @param array<string, mixed> $collection
     *
     * @return list<string>
     */
    private static function titles(array $collection): array
    {
        $titles = array_column($collection['member'], 'title');
        sort($titles);

        return $titles;
    }
}
