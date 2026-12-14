<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Functional\Link;

use PHPUnit\Framework\Attributes\DataProvider;
use Silverback\ApiComponentsBundle\Entity\Core\Route;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Doctrine\QueryCountingMiddleware;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyNavigationLink;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Stub\HubStub;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ApiRequestTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuthenticationTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\CacheControlTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\CacheTagsTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\MercureTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ResourceTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\SiteTrait;

final class LinkTest extends FunctionalTestCase
{
    use ApiRequestTrait;
    use AuthenticationTrait;
    use CacheControlTrait;
    use CacheTagsTrait;
    use MercureTrait;
    use ResourceTrait;
    use SiteTrait;

    public function test_the_url_is_the_path_of_a_live_route(): void
    {
        $client = static::createClient();
        [$link, $route] = self::linkTo('/about');

        $body = self::requestJsonLd($client, 'GET', $link)->toArray();

        self::assertSame(['/about', $route], [$body['url'] ?? null, $body['route'] ?? null]);
    }

    public function test_the_url_is_the_raw_path_when_one_is_set(): void
    {
        $client = static::createClient();
        [$link] = self::linkTo('/about', rawPath: 'https://example.org/contact');

        $body = self::requestJsonLd($client, 'GET', $link)->toArray();

        self::assertSame(['https://example.org/contact', 'https://example.org/contact'], [$body['url'] ?? null, $body['rawPath'] ?? null]);
    }

    public function test_a_link_with_neither_a_route_nor_a_raw_path_has_no_url(): void
    {
        $client = static::createClient();
        $link = new DummyNavigationLink();
        self::persistAndFlush($link);

        $body = self::requestJsonLd($client, 'GET', self::iriOf($link))->toArray();

        self::assertArrayNotHasKey('url', $body);
    }

    #[DataProvider('provideHiddenRoutes')]
    public function test_a_visitor_learns_neither_the_url_nor_the_route_of_a_route_they_may_not_read(string $path, ?string $liveAt): void
    {
        $client = static::createClient();
        [$link] = self::linkTo($path, $liveAt);

        $response = self::requestJsonLd($client, 'GET', $link);

        self::assertResponseIsSuccessful();
        $body = $response->toArray();
        self::assertArrayNotHasKey('url', $body);
        self::assertArrayNotHasKey('route', $body);
        self::assertStringNotContainsString($path, $response->getContent());
    }

    #[DataProvider('provideHiddenRoutes')]
    public function test_a_visitor_sees_the_raw_path_but_not_the_route_of_a_route_they_may_not_read(string $path, ?string $liveAt): void
    {
        $client = static::createClient();
        [$link] = self::linkTo($path, $liveAt, rawPath: '#top');

        $body = self::requestJsonLd($client, 'GET', $link)->toArray();

        self::assertSame('#top', $body['url'] ?? null);
        self::assertArrayNotHasKey('route', $body);
    }

    #[DataProvider('provideHiddenRoutes')]
    public function test_an_admin_reads_the_url_and_route_of_a_route_visitors_may_not_read(string $path, ?string $liveAt): void
    {
        $client = static::createClient();
        [$link, $route] = self::linkTo($path, $liveAt);
        self::loginAsAdmin($client);

        $body = self::requestJsonLd($client, 'GET', $link)->toArray();

        self::assertSame([$path, $route], [$body['url'] ?? null, $body['route'] ?? null]);
    }

    public static function provideHiddenRoutes(): iterable
    {
        yield 'a draft route' => ['/draft', null];
        yield 'a scheduled route' => ['/scheduled', '2999-01-01T00:00:00+00:00'];
        yield 'a route behind route security' => ['/user-area/account', '2000-01-01T00:00:00+00:00'];
    }

    public function test_a_route_under_a_draft_parent_is_hidden_from_a_visitor(): void
    {
        $client = static::createClient();
        $parentPage = self::newPage('parent');
        $childPage = self::newPage('child');
        $childPage->setParentPage($parentPage);
        $link = new DummyNavigationLink();
        $link->route = self::newRoute('/parent/child')->setPage($childPage);
        self::persistAndFlush($parentPage, $childPage, self::newRoute('/parent')->setPage($parentPage)->setLiveAt(null), $link->route, $link);

        $body = self::requestJsonLd($client, 'GET', self::iriOf($link))->toArray();

        self::assertArrayNotHasKey('url', $body);
    }

    public function test_a_visitors_response_carries_the_hidden_routes_tag_so_a_write_to_the_route_purges_it(): void
    {
        $client = static::createClient();
        [$link, $route] = self::linkTo('/draft', null);

        self::requestJsonLd($client, 'GET', $link);

        self::assertResponseHasCacheTag($route);
    }

    public function test_a_visitors_response_expires_when_the_linked_route_goes_live(): void
    {
        $client = static::createClient();
        [$link] = self::linkTo('/soon', (new \DateTimeImmutable('+1 hour'))->format(\DATE_ATOM));

        self::requestJsonLd($client, 'GET', $link);

        self::assertExpiresInSecondsBetween(3590, 3600);
        self::assertSharedMaxAgeAtMost(3600);
    }

    public function test_a_visitors_response_expires_when_the_linked_routes_parent_goes_live(): void
    {
        $client = static::createClient();
        $parentPage = self::newPage('parent');
        $childPage = self::newPage('child');
        $childPage->setParentPage($parentPage);
        $link = new DummyNavigationLink();
        $link->route = self::newRoute('/parent/child')->setPage($childPage);
        self::persistAndFlush($parentPage, $childPage, self::newRoute('/parent')->setPage($parentPage)->setLiveAt(new \DateTimeImmutable('+1 hour')), $link->route, $link);

        self::requestJsonLd($client, 'GET', self::iriOf($link));

        self::assertExpiresInSecondsBetween(3590, 3600);
    }

    public function test_a_visitors_response_expires_when_the_linked_route_stops_being_live(): void
    {
        $client = static::createClient();
        [$link] = self::linkTo('/ending');
        self::setRouteLiveUntil('/ending', new \DateTimeImmutable('+1 hour'));

        self::requestJsonLd($client, 'GET', $link);

        self::assertExpiresInSecondsBetween(3590, 3600);
    }

    public function test_a_visitors_response_linking_to_a_draft_route_does_not_expire(): void
    {
        $client = static::createClient();
        [$link] = self::linkTo('/draft', null);

        self::requestJsonLd($client, 'GET', $link);

        self::assertNull(self::getClient()->getResponse()->getExpires());
    }

    #[DataProvider('provideInvalidRawPaths')]
    public function test_a_raw_path_that_is_not_a_path_or_a_full_url_is_refused(string $rawPath): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $link = new DummyNavigationLink();
        self::persistAndFlush($link);

        $body = self::requestJsonLd($client, 'PATCH', self::iriOf($link), ['rawPath' => $rawPath])->toArray(false);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(['rawPath'], array_column($body['violations'] ?? [], 'propertyPath'));
    }

    public static function provideInvalidRawPaths(): iterable
    {
        yield 'a relative path' => ['contact'];
        yield 'a protocol-relative URL' => ['//example.org/contact'];
        yield 'a script URL' => ['javascript:alert(1)'];
        yield 'a path with a space' => ['/contact us'];
        yield 'a URL with a trailing newline' => ["https://example.org\n"];
        yield 'a raw path over 2048 characters' => ['/' . str_repeat('a', 2048)];
    }

    #[DataProvider('provideValidRawPaths')]
    public function test_a_path_a_fragment_or_a_full_url_is_accepted_as_a_raw_path(string $rawPath): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $link = new DummyNavigationLink();
        self::persistAndFlush($link);

        $body = self::requestJsonLd($client, 'PATCH', self::iriOf($link), ['rawPath' => $rawPath])->toArray();

        self::assertSame([$rawPath, $rawPath], [$body['rawPath'] ?? null, $body['url'] ?? null]);
    }

    public static function provideValidRawPaths(): iterable
    {
        yield 'a path' => ['/contact?team=sales#form'];
        yield 'a fragment' => ['#top'];
        yield 'an https URL' => ['https://example.org/contact'];
        yield 'an http URL in capitals' => ['HTTP://EXAMPLE.ORG'];
        yield 'an email address' => ['mailto:hello@example.org'];
        yield 'a telephone number' => ['tel:+441234567890'];
    }

    public function test_an_admin_links_a_route_by_its_iri_and_the_link_records_it(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $route = self::createRouteWithPage('/about');
        $link = new DummyNavigationLink();
        self::persistAndFlush($link);

        $body = self::requestJsonLd($client, 'PATCH', self::iriOf($link), ['route' => self::iriOf($route)])->toArray();

        self::assertSame([self::iriOf($route), '/about'], [$body['route'] ?? null, $body['url'] ?? null]);
        self::assertSame('/about', self::findByIri(self::iriOf($link))?->route?->getPath());
    }

    public function test_a_link_never_creates_a_route_from_a_nested_document(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $link = new DummyNavigationLink();
        self::persistAndFlush($link);

        $response = self::requestJsonLd($client, 'PATCH', self::iriOf($link), ['route' => ['path' => '/nested', 'name' => 'nested']]);

        self::assertContains($response->getStatusCode(), [400, 422]);
        self::assertSame(0, self::countEntities(Route::class));
    }

    public function test_changing_a_routes_path_purges_and_republishes_every_link_to_it_in_one_query(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $page = self::newPage('about');
        $route = self::newRoute('/about')->setPage($page);
        $otherPage = self::newPage('other');
        $links = [];
        for ($i = 0; $i < 3; ++$i) {
            $links[] = $link = new DummyNavigationLink();
            $link->route = $route;
        }
        $unrelated = new DummyNavigationLink();
        $unrelated->route = self::newRoute('/other')->setPage($otherPage);
        self::persistAndFlush(...[$page, $route, $otherPage, $unrelated->route, ...$links, $unrelated]);
        $linkIris = array_map(self::iriOf(...), $links);
        $unrelatedIri = self::iriOf($unrelated);
        HubStub::clearPublished();
        QueryCountingMiddleware::reset();

        self::requestJsonLd($client, 'PATCH', '/_/routes//about', ['path' => '/about-us']);

        self::assertResponseIsSuccessful();
        self::assertCount(1, array_filter(QueryCountingMiddleware::queries(), static fn (string $sql): bool => str_contains($sql, 'route_id IN')), implode("\n", QueryCountingMiddleware::queries()));
        foreach ($linkIris as $iri) {
            self::assertCacheTagPurged($iri);
            self::assertSame('/about-us', self::mercureUpdateData(self::mercureUpdateFor($iri, false))['url'] ?? null, self::describeMercureUpdates());
        }
        self::assertCacheTagNotPurged($unrelatedIri);
        self::assertSame([], self::mercureUpdatesFor($unrelatedIri));
    }

    public function test_taking_a_route_back_to_draft_republishes_its_links_without_a_url(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        [$link, $route] = self::linkTo('/about');
        HubStub::clearPublished();

        self::requestJsonLd($client, 'PATCH', $route, ['liveAt' => null]);

        self::assertResponseIsSuccessful();
        $public = self::mercureUpdateData(self::mercureUpdateFor($link, false));
        self::assertArrayNotHasKey('url', $public, self::describeMercureUpdates());
        self::assertArrayNotHasKey('route', $public, self::describeMercureUpdates());
    }

    public function test_hiding_a_parent_route_purges_the_tag_a_links_response_carries(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $parentPage = self::newPage('parent');
        $parentPage->uiComponent = 'CwaPagePrimary';
        $childPage = self::newPage('child');
        $childPage->setParentPage($parentPage);
        $parentRoute = self::newRoute('/parent')->setPage($parentPage);
        $link = new DummyNavigationLink();
        $link->route = self::newRoute('/parent/child')->setPage($childPage);
        self::persistAndFlush($parentPage, $childPage, $parentRoute, $link->route, $link);
        $childRoute = self::iriOf($link->route);

        self::requestJsonLd($client, 'PATCH', self::iriOf($parentRoute), ['liveAt' => null]);

        self::assertResponseIsSuccessful();
        self::assertCacheTagPurged($childRoute);
    }

    public function test_a_manifest_holds_no_url_of_a_link_on_the_page(): void
    {
        $client = static::createClient();
        $link = new DummyNavigationLink();
        $link->rawPath = '/elsewhere';
        self::createRoutedPageWithComponent('/home', $link);

        $response = self::requestJsonLd($client, 'GET', '/_/resource_manifest//home');

        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('/elsewhere', $response->getContent());
    }

    /**
     * @return array{string, string}
     */
    private static function linkTo(string $path, ?string $liveAt = '2000-01-01T00:00:00+00:00', ?string $rawPath = null): array
    {
        $page = self::newPage('linked-' . trim($path, '/'));
        $route = self::newRoute($path)->setPage($page)->setLiveAt(null === $liveAt ? null : new \DateTimeImmutable($liveAt));
        $link = new DummyNavigationLink();
        $link->route = $route;
        $link->rawPath = $rawPath;
        self::persistAndFlush($page, $route, $link);

        return [self::iriOf($link), self::iriOf($route)];
    }
}
