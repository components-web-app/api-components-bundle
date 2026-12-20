<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Functional\HttpCache;

use Cwa\ApiBundle\Entity\Component\Collection;
use Cwa\ApiBundle\Entity\Core\ComponentPosition;
use Cwa\ApiBundle\Entity\Core\Layout;
use Cwa\ApiBundle\Entity\Core\Page;
use Cwa\ApiBundle\Fixture\CwaFixtureBuilder;
use Cwa\ApiBundle\Tests\Functional\FunctionalTestCase;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Doctrine\QueryCountingMiddleware;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyComponent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyPublishableComponent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\PageDataWithComponent;
use Cwa\ApiBundle\Tests\Functional\Trait\ApiRequestTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\AuthenticationTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\CacheTagsTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\CwaFixtureTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\MercureTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\SiteTrait;
use Doctrine\Common\Collections\Collection as DoctrineCollection;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * @phpstan-type CachedResponse array{url: string, path: ?string, tags: list<string>}
 */
final class HiddenContentPurgeTest extends FunctionalTestCase
{
    use ApiRequestTrait;
    use AuthenticationTrait;
    use CacheTagsTrait;
    use CwaFixtureTrait;
    use MercureTrait;
    use SiteTrait;

    private const string FUTURE = '2999-01-01T00:00:00+00:00';
    private const string PAST = '2020-01-01T00:00:00+00:00';

    /**
     * @return iterable<string, array{?string}>
     */
    public static function provideDatesThatAreNotLive(): iterable
    {
        yield 'draft' => [null];
        yield 'scheduled' => [self::FUTURE];
    }

    #[DataProvider('provideDatesThatAreNotLive')]
    public function test_hiding_a_parent_route_purges_every_cached_response_below_it(?string $liveAt): void
    {
        $site = self::createConference();
        $cached = self::cacheAnonymously([...self::belowTheConference($site), $site['talks']]);
        $cached[] = self::cachePositionOnPath($site['position'], '/conference/talk');

        $purged = self::writeAsAdmin('PATCH', '/_/routes//conference', ['liveAt' => $liveAt]);

        self::assertAllPurged($cached, $purged);
        self::assertNoneReadableAnonymously(self::belowTheConference($site));
        self::assertContains('/_/routes', $purged);
        self::assertContains('/_/pages', $purged);
        self::assertContains('/page_data/page_data_with_components', $purged);
    }

    public function test_ending_a_parent_route_purges_every_cached_response_below_it(): void
    {
        $site = self::createConference();
        $cached = self::cacheAnonymously([...self::belowTheConference($site), $site['talks']]);
        $cached[] = self::cachePositionOnPath($site['position'], '/conference/talk');

        $purged = self::writeAsAdmin('PATCH', '/_/routes//conference', ['liveAt' => self::PAST, 'liveUntil' => '2021-01-01T00:00:00+00:00']);

        self::assertAllPurged($cached, $purged);
        self::assertNoneReadableAnonymously(self::belowTheConference($site));
        self::assertContains('/_/routes', $purged);
        self::assertContains('/_/pages', $purged);
    }

    public function test_clearing_a_parent_routes_past_end_purges_what_was_cached_without_its_descendants(): void
    {
        $site = self::createConference();
        self::setRouteLiveUntil('/conference', new \DateTimeImmutable('-1 hour'));
        $cached = self::cacheAnonymously(['/_/routes', '/_/pages', '/page_data/page_data_with_components', $site['talks'], '/_/routes//old-talk', '/_/resource_manifest//old-talk']);

        $purged = self::writeAsAdmin('PATCH', '/_/routes//conference', ['liveUntil' => null]);

        self::assertAllPurged($cached, $purged);
    }

    public function test_an_end_date_in_the_future_purges_nothing_below_the_route(): void
    {
        $site = self::createConference();

        $purged = self::writeAsAdmin('PATCH', '/_/routes//conference', ['liveUntil' => self::FUTURE]);

        self::assertSame([], array_values(array_intersect(self::belowTheConference($site), $purged)));
    }

    public function test_hiding_a_parent_route_does_not_purge_every_rendered_page_because_each_carries_the_iri_of_its_route(): void
    {
        self::createConference();

        $purged = self::writeAsAdmin('PATCH', '/_/routes//conference', ['liveAt' => null]);

        self::assertContains('/_/routes//conference/programme', $purged);
        self::assertContains('/_/routes//conference/talk', $purged);
        self::assertNotContains('cwa-html', $purged);
    }

    public function test_hiding_a_parent_route_leaves_the_layout_the_template_and_the_pages_that_are_still_live(): void
    {
        $site = self::createConference();

        $purged = self::writeAsAdmin('PATCH', '/_/routes//conference', ['liveAt' => null]);

        $stillPublic = [$site['layoutComponent'], $site['template'], $site['templateComponent'], $site['about'], $site['keynote'], $site['keynoteComponent']];
        self::assertSame([], array_values(array_intersect($stillPublic, $purged)));
        self::cacheAnonymously($stillPublic);
    }

    public function test_hiding_the_last_live_page_data_of_a_template_purges_the_template_and_its_components(): void
    {
        $site = self::createConference();
        self::setRouteLiveAt('/conference', null);
        self::changeEntity(PageDataWithComponent::class, ['title' => 'Unlisted'], static function (PageDataWithComponent $pageData): void {
            $pageData->isReachableWithoutRoute = false;
        });
        $urls = [$site['template'], $site['templateComponent'], $site['keynote'], $site['keynoteComponent']];
        $cached = self::cacheAnonymously($urls);

        $purged = self::writeAsAdmin('PATCH', '/_/routes//keynote', ['liveAt' => null]);

        self::assertAllPurged($cached, $purged);
        self::assertNoneReadableAnonymously($urls);
        self::assertNotContains($site['layoutComponent'], $purged);
    }

    public function test_hiding_the_last_live_page_of_a_layout_purges_the_layouts_components(): void
    {
        $component = new DummyComponent();
        self::buildSite(static function (CwaFixtureBuilder $cwa) use ($component): void {
            $cwa->layout('only', 'Primary')->group('header')->add($component);
            $cwa->page('only', 'Primary', 'only', route: '/only')->title('Only');
        });
        $urls = [self::iriOf($component)];
        $cached = self::cacheAnonymously($urls);

        $purged = self::writeAsAdmin('PATCH', '/_/routes//only', ['liveAt' => null]);

        self::assertAllPurged($cached, $purged);
        self::assertNoneReadableAnonymously($urls);
    }

    public function test_hiding_a_parent_route_publishes_no_mercure_update_for_what_is_below_it(): void
    {
        $site = self::createConference();

        self::writeAsAdmin('PATCH', '/_/routes//conference', ['liveAt' => null]);

        foreach ([...self::belowTheConference($site), $site['talks'], $site['position']] as $iri) {
            self::assertSame([], self::mercureUpdatesInLastRequestFor($iri), $iri);
        }
    }

    public function test_making_a_parent_route_live_purges_what_was_cached_without_its_descendants(): void
    {
        $site = self::createConference();
        self::setRouteLiveAt('/conference', null);
        $cached = self::cacheAnonymously(['/_/routes', '/_/pages', '/page_data/page_data_with_components', $site['talks'], '/_/routes//old-talk', '/_/resource_manifest//old-talk']);

        $purged = self::writeAsAdmin('PATCH', '/_/routes//conference', ['liveAt' => self::PAST]);

        self::assertAllPurged($cached, $purged);
    }

    public function test_a_live_at_change_that_keeps_a_route_live_purges_nothing_below_it(): void
    {
        $site = self::createConference();

        $purged = self::writeAsAdmin('PATCH', '/_/routes//conference', ['liveAt' => self::PAST]);

        self::assertSame([], array_values(array_intersect(self::belowTheConference($site), $purged)));
    }

    public function test_moving_a_page_under_a_draft_parent_purges_its_subtree(): void
    {
        $site = self::createConference();
        $draft = self::createDraftPage();
        $cached = self::cacheAnonymously([$site['conference'], ...self::belowTheConference($site)]);

        $purged = self::writeAsAdmin('PATCH', $site['conference'], ['parentPage' => $draft]);

        self::assertAllPurged($cached, $purged);
        self::assertNoneReadableAnonymously([$site['conference'], $site['programme'], $site['talk'], $site['programmeComponent'], $site['nestedComponent'], $site['talkComponent']]);
    }

    public function test_moving_the_last_live_child_away_purges_its_old_unrouted_parent(): void
    {
        $component = new DummyComponent();
        self::buildSite(static function (CwaFixtureBuilder $cwa) use ($component): void {
            $cwa->layout('main', 'Primary');
            $parent = $cwa->page('section', 'Primary', 'main')->title('Section')->withoutRoute();
            $parent->group('main')->add($component);
            $parent->nested(static function (CwaFixtureBuilder $cwa): void {
                $cwa->page('child', 'Primary', 'main', route: '/child')->title('Child');
            });
        });
        $urls = [self::pageIri('section'), self::iriOf($component)];
        $child = self::pageIri('child');
        $cached = self::cacheAnonymously($urls);

        $purged = self::writeAsAdmin('PATCH', $child, ['parentPage' => null]);

        self::assertAllPurged($cached, $purged);
        self::assertNoneReadableAnonymously($urls);
    }

    public function test_unsetting_a_pages_route_purges_the_page_its_manifest_and_its_components(): void
    {
        $site = self::createConference();
        $urls = [$site['programme'], $site['programmeComponent'], $site['nestedComponent']];
        $cached = self::cacheAnonymously([...$urls, '/_/resource_manifest//conference/programme']);

        $purged = self::writeAsAdmin('PATCH', $site['programme'], ['route' => null]);

        self::assertAllPurged($cached, $purged);
        self::assertNoneReadableAnonymously($urls);
    }

    public function test_deleting_a_pages_route_purges_the_page_and_its_components(): void
    {
        $site = self::createConference();
        $urls = [$site['programme'], $site['programmeComponent'], $site['nestedComponent']];
        $cached = self::cacheAnonymously($urls);

        $purged = self::writeAsAdmin('DELETE', '/_/routes//conference/programme');

        self::assertAllPurged($cached, $purged);
        self::assertNoneReadableAnonymously($urls);
    }

    public function test_giving_an_unrouted_parent_a_draft_route_purges_its_children(): void
    {
        self::buildSite(static function (CwaFixtureBuilder $cwa): void {
            $cwa->layout('main', 'Primary');
            $cwa->page('section', 'Primary', 'main')->title('Section')->withoutRoute()->nested(static function (CwaFixtureBuilder $cwa): void {
                $cwa->page('child', 'Primary', 'main', route: '/section/child')->title('Child');
            });
        });
        $urls = [self::pageIri('section'), self::pageIri('child'), '/_/routes//section/child'];
        $cached = self::cacheAnonymously($urls);

        $purged = self::writeAsAdmin('POST', '/_/routes', ['path' => '/section', 'name' => 'section', 'page' => $urls[0], 'liveAt' => null]);

        self::assertAllPurged($cached, $purged);
        self::assertNoneReadableAnonymously($urls);
    }

    public function test_switching_off_reachable_without_route_purges_the_page_data_its_component_and_its_dynamic_positions(): void
    {
        $site = self::createConference();
        $urls = [$site['unlisted'], $site['unlistedComponent']];
        $cached = self::cacheAnonymously($urls);
        $cached[] = self::cachePositionOnPath($site['position'], $site['unlisted']);

        $purged = self::writeAsAdmin('PATCH', $site['unlisted'], ['isReachableWithoutRoute' => false]);

        self::assertAllPurged($cached, $purged);
        self::assertNoneReadableAnonymously($urls);
    }

    public function test_renaming_a_route_into_a_path_behind_route_security_purges_its_page_data_and_component(): void
    {
        $site = self::createConference();
        $urls = [$site['keynote'], $site['keynoteComponent']];
        $cached = self::cacheAnonymously($urls);

        $purged = self::writeAsAdmin('PATCH', '/_/routes//keynote', ['path' => '/user-area/keynote']);

        self::assertAllPurged($cached, $purged);
        self::assertNoneReadableAnonymously($urls);
    }

    public function test_deleting_a_template_purges_the_page_data_and_routes_the_database_removes_with_it(): void
    {
        $site = self::createConference();
        $cached = self::cacheAnonymously([$site['keynote'], '/_/routes//keynote']);

        $purged = self::writeAsAdmin('DELETE', $site['template']);

        self::assertAllPurged($cached, $purged);
    }

    public function test_deleting_a_page_purges_a_component_that_is_also_on_a_draft_page(): void
    {
        $site = self::createContainerOnADraftPageAnd('a live page');
        $urls = [$site['container'], $site['contained']];
        $cached = self::cacheAnonymously($urls);

        $purged = self::writeAsAdmin('DELETE', $site['livePage']);

        self::assertAllPurged($cached, $purged);
        self::assertNoneReadableAnonymously($urls);
    }

    public function test_the_number_of_queries_does_not_grow_with_the_number_of_descendants(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $countQueries = static function (string $path, int $children) use ($client): int {
            self::buildSite(static function (CwaFixtureBuilder $cwa) use ($path, $children): void {
                $cwa->layout('main', 'Primary');
                $cwa->page('parent' . $path, 'Primary', 'main', route: $path)->title('Parent')->nested(static function (CwaFixtureBuilder $cwa) use ($path, $children): void {
                    for ($i = 0; $i < $children; ++$i) {
                        $cwa->page(\sprintf('child%s%d', $path, $i), 'Primary', 'main', route: \sprintf('%s/child-%d', $path, $i))->title('Child')
                            ->group('main')->add(new DummyComponent())->add(new DummyComponent());
                    }
                });
            });
            QueryCountingMiddleware::reset();
            self::requestJsonLd($client, 'PATCH', '/_/routes/' . $path, ['liveAt' => null]);
            self::assertResponseStatusCodeSame(200);
            $count = QueryCountingMiddleware::count();
            self::assertCount($children * 2, array_filter(array_unique(self::purgedCacheTags()), static fn (string $tag): bool => str_starts_with($tag, '/component/dummy_components/')));

            return $count;
        };

        $countQueries('/warm', 1);

        self::assertSame($countQueries('/few', 2), $countQueries('/many', 12));
    }

    /**
     * @return iterable<string, array{\Closure(array<string, string>): array{string, string, array<string, mixed>}}>
     */
    public static function provideWritesThatEmptyAPageDataProperty(): iterable
    {
        yield 'cleared' => [static fn (array $site): array => ['PATCH', $site['livePageData'], ['component' => null]]];
        yield 'given another component' => [static fn (array $site): array => ['PATCH', $site['livePageData'], ['component' => $site['other']]]];
        yield 'moved into a draft page' => [static fn (array $site): array => ['POST', $site['container'] . '/move', ['from' => ['pageData' => $site['livePageData'], 'property' => 'component'], 'to' => ['componentGroup' => $site['draftGroup']]]]];
    }

    /**
     * @param \Closure(array<string, string>): array{string, string, array<string, mixed>} $write
     */
    #[DataProvider('provideWritesThatEmptyAPageDataProperty')]
    public function test_a_component_is_purged_when_the_live_page_data_property_holding_it_is(\Closure $write): void
    {
        $site = self::createContainerOnADraftPageAnd('live page data');
        $urls = [$site['container'], $site['contained']];
        $cached = self::cacheAnonymously($urls);

        $purged = self::writeAsAdmin(...$write($site));

        self::assertAllPurged($cached, $purged);
        self::assertNoneReadableAnonymously($urls);
    }

    public function test_a_container_in_no_page_and_what_it_contains_are_purged_when_draft_page_data_takes_the_container(): void
    {
        $container = new DummyComponent();
        $contained = new DummyComponent();
        $pageData = self::newPageData('Draft', null);
        self::buildSite(static function (CwaFixtureBuilder $cwa) use ($container, $contained, $pageData): void {
            $cwa->component($container)->group('nested')->add($contained);
            $cwa->layout('main', 'Primary');
            $cwa->page('template', 'Primary', 'main', isTemplate: true);
            $cwa->pageData($pageData, 'template', route: '/draft')->liveAt(null);
        });
        $urls = [self::iriOf($container), self::iriOf($contained)];
        $pageDataIri = self::iriOf($pageData);
        $cached = self::cacheAnonymously($urls);

        $purged = self::writeAsAdmin('PATCH', $pageDataIri, ['component' => $urls[0]]);

        self::assertAllPurged($cached, $purged);
        self::assertNoneReadableAnonymously($urls);
    }

    public function test_renaming_page_data_with_an_open_child_behind_route_security_purges_the_components_it_holds(): void
    {
        $component = new DummyComponent();
        $pageData = self::newPageData('Section', $component);
        self::buildSite(static function (CwaFixtureBuilder $cwa) use ($pageData): void {
            $cwa->layout('main', 'Primary');
            $cwa->page('template', 'Primary', 'main', isTemplate: true);
            $cwa->pageData($pageData, 'template', route: '/section')->nested(static function (CwaFixtureBuilder $cwa): void {
                $cwa->page('child', 'Primary', 'main', route: '/section/child')->title('Child');
            });
        });
        $urls = [self::iriOf($pageData), self::iriOf($component)];
        $cached = self::cacheAnonymously([...$urls, '/page_data/page_data_with_components']);

        $purged = self::writeAsAdmin('PATCH', '/_/routes//section', ['path' => '/user-area/section']);

        self::assertAllPurged($cached, $purged);
        self::assertNoneReadableAnonymously($urls);
    }

    /**
     * @return iterable<string, array{\Closure(array<string, string>): array{string, string, 2?: array<string, mixed>}}>
     */
    public static function provideWritesThatTakeAPositionOffAPage(): iterable
    {
        yield 'deleted' => [static fn (array $site): array => ['DELETE', $site['livePosition']]];
        yield 'given another component' => [static fn (array $site): array => ['PATCH', $site['livePosition'], ['component' => $site['other']]]];
        yield 'moved into a draft page' => [static fn (array $site): array => ['PATCH', $site['livePosition'], ['componentGroup' => $site['draftGroup']]]];
        yield 'in a group that is deleted' => [static fn (array $site): array => ['DELETE', $site['liveGroup']]];
    }

    /**
     * @param \Closure(array<string, string>): array{string, string, 2?: array<string, mixed>} $write
     */
    #[DataProvider('provideWritesThatTakeAPositionOffAPage')]
    public function test_a_component_and_what_it_contains_are_purged_when_its_live_position_is(\Closure $write): void
    {
        $site = self::createContainerOnADraftPageAnd('a live page');
        $urls = [$site['container'], $site['contained']];
        $cached = self::cacheAnonymously($urls);

        $purged = self::writeAsAdmin(...$write($site));

        self::assertAllPurged($cached, $purged);
        self::assertNoneReadableAnonymously($urls);
    }

    public function test_a_component_and_what_it_contains_are_purged_when_their_group_is_taken_off_a_live_layout(): void
    {
        $container = new DummyComponent();
        $contained = new DummyComponent();
        self::buildSite(static function (CwaFixtureBuilder $cwa) use ($container, $contained): void {
            $cwa->component($container)->group('nested')->add($contained);
            $cwa->layout('main', 'Primary')->group('header')->add($container);
            $cwa->page('live', 'Primary', 'main', route: '/live')->title('Live');
            $cwa->page('draft', 'Primary', 'main', route: '/draft')->title('Draft')->liveAt(null)->group('main')->add($container);
        });
        $urls = [self::iriOf($container), self::iriOf($contained)];
        $layout = static::getEntityManager()->getRepository(Layout::class)->findOneBy(['reference' => 'main']);
        \assert($layout instanceof Layout);
        $layoutIri = self::iriOf($layout);
        $cached = self::cacheAnonymously($urls);

        $purged = self::writeAsAdmin('PATCH', $layoutIri, ['componentGroups' => []]);

        self::assertAllPurged($cached, $purged);
        self::assertNoneReadableAnonymously($urls);
    }

    public function test_clearing_a_to_many_association_purges_what_removing_its_items_one_by_one_purges(): void
    {
        $purgedBy = static function (string $suffix, \Closure $empty): array {
            $container = new DummyComponent();
            $contained = new DummyComponent();
            self::buildSite(static function (CwaFixtureBuilder $cwa) use ($container, $contained, $suffix): void {
                $cwa->layout('main', 'Primary');
                $cwa->component($container)->group('nested')->add($contained);
                $cwa->page('live' . $suffix, 'Primary', 'main', route: '/live' . $suffix)->title('Live')->group('main')->add($container);
            });
            $pageIri = self::pageIri('live' . $suffix);
            $names = [self::iriOf($container) => 'container', self::iriOf($contained) => 'contained', $pageIri => 'page', self::manifestCacheTag($pageIri) => 'manifest'];
            $collector = self::traceOutsideAnHttpRequest(static function () use ($suffix, $empty): void {
                $page = static::getEntityManager()->getRepository(Page::class)->findOneBy(['reference' => 'live' . $suffix]);
                \assert($page instanceof Page);
                $empty($page->getComponentGroups());
                static::getEntityManager()->flush();
            });
            $purged = array_map(static fn (string $tag): string => $names[$tag] ?? $tag, array_unique(self::purgedCacheTags($collector)));
            sort($purged);

            return $purged;
        };

        $oneByOne = $purgedBy('-one', static function (DoctrineCollection $groups): void {
            foreach ($groups->toArray() as $group) {
                $groups->removeElement($group);
            }
        });

        self::assertSame([], array_diff(['container', 'contained', 'page', 'manifest'], $oneByOne));
        self::assertSame($oneByOne, $purgedBy('-two', static function (DoctrineCollection $groups): void {
            $groups->clear();
        }));
    }

    #[DataProvider('provideDatesThatAreNotLive')]
    public function test_a_container_that_stops_being_published_purges_what_it_holds_at_any_depth(?string $publishedAt): void
    {
        $container = new DummyPublishableComponent();
        $container->setPublishedAt(new \DateTime(self::PAST));
        $child = new DummyComponent();
        $grandchild = new DummyComponent();
        self::buildSite(static function (CwaFixtureBuilder $cwa) use ($container, $child, $grandchild): void {
            $cwa->component($container)->group('outer')->add($child);
            $cwa->component($child)->group('inner')->add($grandchild);
            $cwa->layout('main', 'Primary');
            $cwa->page('live', 'Primary', 'main', route: '/live')->title('Live')->group('main')->add($container);
        });
        $containerIri = self::iriOf($container);
        $urls = [self::iriOf($child), self::iriOf($grandchild)];
        $cached = self::cacheAnonymously($urls);

        $collector = self::traceOutsideAnHttpRequest(static function () use ($containerIri, $publishedAt): void {
            $container = self::findByIri($containerIri);
            \assert($container instanceof DummyPublishableComponent);
            $container->setPublishedAt(null === $publishedAt ? null : new \DateTime($publishedAt));
            static::getEntityManager()->flush();
        });

        self::assertAllPurged($cached, self::purgedCacheTags($collector));
        self::assertNoneReadableAnonymously($urls);
    }

    /**
     * @return array<string, string>
     */
    private static function createConference(): array
    {
        $components = [];
        foreach (['layoutComponent', 'templateComponent', 'programmeComponent', 'nestedComponent', 'talkComponent', 'keynoteComponent', 'unlistedComponent'] as $name) {
            $components[$name] = new DummyComponent();
        }
        $components['talks'] = (new Collection())->setResourceIri('/page_data/page_data_with_components');
        $pageData = [
            'talk' => self::newPageData('Talk', $components['talkComponent']),
            'keynote' => self::newPageData('Keynote', $components['keynoteComponent']),
            'unlisted' => self::newPageData('Unlisted', $components['unlistedComponent']),
        ];
        $pageData['unlisted']->isReachableWithoutRoute = true;
        self::buildSite(static function (CwaFixtureBuilder $cwa) use ($components, $pageData): void {
            $cwa->layout('main', 'Primary')->group('header')->add($components['layoutComponent']);
            $cwa->page('template', 'Primary', 'main', isTemplate: true)->title('Template')->group('main')->add($components['templateComponent'])->pageDataPosition(PageDataWithComponent::class, 'component');
            $cwa->component($components['programmeComponent'])->group('nested')->add($components['nestedComponent']);
            $cwa->page('about', 'Primary', 'main', route: '/about')->title('About')->group('main')->add($components['talks']);
            $cwa->pageData($pageData['keynote'], 'template', route: '/keynote');
            $cwa->pageData($pageData['unlisted'], 'template')->withoutRoute();
            $cwa->page('conference', 'Primary', 'main', route: '/conference')->title('Conference')->nested(static function (CwaFixtureBuilder $cwa) use ($components, $pageData): void {
                $cwa->page('programme', 'Primary', 'main', route: '/conference/programme')->title('Programme')->group('main')->add($components['programmeComponent']);
                $cwa->pageData($pageData['talk'], 'template', route: '/conference/talk', routeName: 'talk');
            });
            $cwa->redirect('/old-talk', to: 'talk');
        });
        $position = static::getEntityManager()->getRepository(ComponentPosition::class)->findOneBy(['pageDataProperty' => 'component']);
        \assert($position instanceof ComponentPosition);

        $site = array_map(self::iriOf(...), [...$components, ...$pageData, 'position' => $position]);
        foreach (['about', 'template', 'conference', 'programme'] as $reference) {
            $site[$reference] = self::pageIri($reference);
        }
        static::rebootKernel();

        return $site;
    }

    /**
     * @param array<string, string> $site
     *
     * @return list<string>
     */
    private static function belowTheConference(array $site): array
    {
        return [
            '/_/routes//conference/programme',
            '/_/routes//conference/talk',
            '/_/resource_manifest//conference/programme',
            '/_/resource_manifest//conference/talk',
            $site['programme'],
            $site['talk'],
            $site['programmeComponent'],
            $site['nestedComponent'],
            $site['talkComponent'],
        ];
    }

    private static function createDraftPage(): string
    {
        self::buildSite(static function (CwaFixtureBuilder $cwa): void {
            $cwa->layout('main', 'Primary');
            $cwa->page('draft', 'Primary', 'main', route: '/draft')->title('Draft')->liveAt(null);
        });

        return self::pageIri('draft');
    }

    /**
     * @return array<string, string>
     */
    private static function createContainerOnADraftPageAnd(string $where): array
    {
        $container = new DummyComponent();
        $contained = new DummyComponent();
        $other = new DummyComponent();
        $pageData = self::newPageData('Live', 'live page data' === $where ? $container : null);
        self::buildSite(static function (CwaFixtureBuilder $cwa) use ($container, $contained, $other, $pageData, $where): void {
            $cwa->layout('main', 'Primary');
            $cwa->component($container)->group('nested')->add($contained);
            $cwa->page('other', 'Primary', 'main', route: '/other')->title('Other')->group('main')->add($other);
            $cwa->page('draft', 'Primary', 'main', route: '/draft')->title('Draft')->liveAt(null)->group('main')->add($container);
            $cwa->page('template', 'Primary', 'main', isTemplate: true)->title('Template');
            $cwa->pageData($pageData, 'template', route: '/live-data');
            $live = $cwa->page('live', 'Primary', 'main', route: '/live')->title('Live')->group('main');
            $live->add('a live page' === $where ? $container : new DummyComponent());
        });
        $groupOf = static function (string $reference): object {
            $page = static::getEntityManager()->getRepository(Page::class)->findOneBy(['reference' => $reference]);
            \assert($page instanceof Page);

            return $page->getComponentGroups()->first();
        };

        $site = [
            'container' => self::iriOf($container),
            'contained' => self::iriOf($contained),
            'other' => self::iriOf($other),
            'livePageData' => self::iriOf($pageData),
            'livePage' => self::pageIri('live'),
            'liveGroup' => self::iriOf($groupOf('live')),
            'livePosition' => self::iriOf($groupOf('live')->componentPositions->first()),
            'draftGroup' => self::iriOf($groupOf('draft')),
        ];
        static::rebootKernel();

        return $site;
    }

    private static function newPageData(string $title, ?DummyComponent $component): PageDataWithComponent
    {
        $pageData = new PageDataWithComponent();
        $pageData->setTitle($title);
        $pageData->component = $component;

        return $pageData;
    }

    private static function pageIri(string $reference): string
    {
        $page = static::getEntityManager()->getRepository(Page::class)->findOneBy(['reference' => $reference]);
        \assert($page instanceof Page);

        return self::iriOf($page);
    }

    /**
     * @template T of object
     *
     * @param class-string<T>      $class
     * @param array<string, mixed> $criteria
     * @param \Closure(T): void    $change
     */
    private static function changeEntity(string $class, array $criteria, \Closure $change): void
    {
        $entity = static::getEntityManager()->getRepository($class)->findOneBy($criteria);
        \assert($entity instanceof $class);
        $change($entity);
        static::getEntityManager()->flush();
        static::rebootKernel();
    }

    /**
     * @param list<string> $urls
     *
     * @return list<CachedResponse>
     */
    private static function cacheAnonymously(array $urls): array
    {
        return array_map(static fn (string $url): array => self::cacheResponse($url, null), $urls);
    }

    /**
     * @return CachedResponse
     */
    private static function cachePositionOnPath(string $position, string $path): array
    {
        return self::cacheResponse($position, $path);
    }

    /**
     * @return CachedResponse
     */
    private static function cacheResponse(string $url, ?string $path): array
    {
        $response = self::requestJsonLd(static::createClient(), 'GET', $url, null, null === $path ? [] : ['path' => $path]);
        self::assertSame(200, $response->getStatusCode(), $url);
        self::assertStringContainsString('public', $response->getHeaders()['cache-control'][0], $url);
        if (null !== $path) {
            self::assertArrayHasKey('component', $response->toArray(), $url);
        }
        $tags = self::responseCacheTags();
        static::rebootKernel();

        return ['url' => $url, 'path' => $path, 'tags' => $tags];
    }

    /**
     * @param array<string, mixed>|null $body
     *
     * @return list<string>
     */
    private static function writeAsAdmin(string $method, string $url, ?array $body = null): array
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        self::requestJsonLd($client, $method, $url, $body);
        self::assertResponseIsSuccessful();

        return self::purgedCacheTags();
    }

    /**
     * @return list<string>
     */
    private static function mercureUpdatesInLastRequestFor(string $iri): array
    {
        $data = [];
        foreach (self::mercureUpdatesInLastRequest() as $update) {
            if (str_contains(implode(' ', $update->getTopics()), $iri)) {
                $data[] = $update->getData();
            }
        }

        return $data;
    }

    /**
     * @param list<CachedResponse> $cached
     * @param list<string>         $purged
     */
    private static function assertAllPurged(array $cached, array $purged): void
    {
        $stale = array_filter($cached, static fn (array $response): bool => [] === array_intersect($response['tags'], $purged));

        self::assertSame([], array_map(static fn (array $response): string => \sprintf('%s %s tagged %s', $response['url'], $response['path'], implode(' ', $response['tags'])), array_values($stale)), 'These cached responses were not purged.');
    }

    /**
     * @param list<string> $urls
     */
    private static function assertNoneReadableAnonymously(array $urls): void
    {
        $readable = [];
        foreach ($urls as $url) {
            static::rebootKernel();
            if (200 === self::requestJsonLd(static::createClient(), 'GET', $url)->getStatusCode()) {
                $readable[] = $url;
            }
        }

        self::assertSame([], $readable, 'These are still public, so the test proves nothing about them.');
    }
}
