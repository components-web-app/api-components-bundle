<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Functional\Page;

use ApiPlatform\Metadata\IriConverterInterface;
use ApiPlatform\Test\Client;
use Cwa\ApiBundle\Entity\Core\AbstractPage;
use Cwa\ApiBundle\Entity\Core\AbstractPageData;
use Cwa\ApiBundle\Entity\Core\Layout;
use Cwa\ApiBundle\Entity\Core\Page;
use Cwa\ApiBundle\Tests\Functional\FunctionalTestCase;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\AnnouncementPageData;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\PageData;
use Cwa\ApiBundle\Tests\Functional\Trait\ApiRequestTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\AuthenticationTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\JsonTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\SiteTrait;
use PHPUnit\Framework\Attributes\DataProvider;

final class ListSortingTest extends FunctionalTestCase
{
    use ApiRequestTrait;
    use AuthenticationTrait;
    use JsonTrait;
    use SiteTrait;

    private const string SAME_TIME = '2026-01-01 12:00:00';

    /**
     * @param list<string> $expected
     */
    #[DataProvider('modifiedAtOrders')]
    public function test_pages_are_sorted_by_when_they_were_modified(string $direction, array $expected): void
    {
        $client = self::adminClient();
        foreach (self::modifiedTimes() as $title => $modifiedAt) {
            self::createTitledPage($title, modifiedAt: $modifiedAt);
        }

        self::assertSame($expected, self::listed($client, '/_/pages?order[modifiedAt]=' . $direction));
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('modifiedAtOrders')]
    public function test_layouts_are_sorted_by_when_they_were_modified(string $direction, array $expected): void
    {
        $client = self::adminClient();
        foreach (self::modifiedTimes() as $reference => $modifiedAt) {
            self::createDatedLayout($reference, $modifiedAt);
        }

        self::assertSame($expected, self::listed($client, '/_/layouts?order[modifiedAt]=' . $direction, 'reference'));
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('modifiedAtOrders')]
    public function test_page_data_is_sorted_by_when_it_was_modified(string $direction, array $expected): void
    {
        $client = self::adminClient();
        foreach (self::modifiedTimes() as $title => $modifiedAt) {
            self::createTitledPageData(new PageData(), $title, modifiedAt: $modifiedAt);
        }

        self::assertSame($expected, self::listed($client, '/page_data/page_datas?order[modifiedAt]=' . $direction));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function modifiedAtOrders(): iterable
    {
        yield 'ascending' => ['asc', ['oldest', 'middle', 'newest']];
        yield 'descending' => ['desc', ['newest', 'middle', 'oldest']];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('routePathOrders')]
    public function test_pages_are_sorted_by_route_path_with_unrouted_pages_last(string $direction, array $expected): void
    {
        $client = self::adminClient();
        foreach (self::routePaths() as $title => $path) {
            self::createTitledPage($title, $path);
        }

        self::assertSame($expected, self::listed($client, '/_/pages?order[route.path]=' . $direction));
        self::assertJsonNodeSame('totalItems', 3);
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('routePathOrders')]
    public function test_page_data_is_sorted_by_route_path_with_unrouted_page_data_last(string $direction, array $expected): void
    {
        $client = self::adminClient();
        foreach (self::routePaths() as $title => $path) {
            self::createTitledPageData(new PageData(), $title, $path);
        }

        self::assertSame($expected, self::listed($client, '/page_data/page_datas?order[route.path]=' . $direction));
        self::assertJsonNodeSame('totalItems', 3);
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function routePathOrders(): iterable
    {
        yield 'ascending' => ['asc', ['a page', 'b page', 'unrouted']];
        yield 'descending' => ['desc', ['b page', 'a page', 'unrouted']];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('pageCountOrders')]
    public function test_layouts_are_sorted_by_how_many_pages_use_them(string $direction, array $expected): void
    {
        $client = self::adminClient();
        foreach (['one page' => 1, 'no pages' => 0, 'two pages' => 2] as $reference => $count) {
            $layout = self::createDatedLayout($reference);
            for ($i = 0; $i < $count; ++$i) {
                self::createTitledPage($reference . $i, layout: $layout);
            }
        }

        self::assertSame($expected, self::listed($client, '/_/layouts?order[pageCount]=' . $direction, 'reference'));
        self::assertJsonNodeSame('totalItems', 3);
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function pageCountOrders(): iterable
    {
        yield 'ascending' => ['asc', ['no pages', 'one page', 'two pages']];
        yield 'descending' => ['desc', ['two pages', 'one page', 'no pages']];
    }

    #[DataProvider('tiedLists')]
    public function test_rows_with_equal_values_are_each_listed_once_across_pages_in_id_order(string $url, string $direction): void
    {
        $client = self::adminClient();
        $expected = [];
        for ($i = 0; $i < 5; ++$i) {
            $row = match (true) {
                str_starts_with($url, '/_/pages') => self::createTitledPage('row ' . $i, modifiedAt: self::SAME_TIME),
                str_starts_with($url, '/_/layouts') => self::createDatedLayout('row ' . $i),
                default => self::createTitledPageData(new PageData(), 'row ' . $i, modifiedAt: self::SAME_TIME),
            };
            $expected[] = static::getContainer()->get(IriConverterInterface::class)->getIriFromResource($row);
        }
        sort($expected);
        if ('desc' === $direction) {
            $expected = array_reverse($expected);
        }

        $listed = [];
        foreach ([1, 2, 3] as $page) {
            $listed = [...$listed, ...self::listed($client, $url . '&perPage=2&page=' . $page, '@id')];
        }

        self::assertSame($expected, $listed);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function tiedLists(): iterable
    {
        yield 'pages modified together' => ['/_/pages?order[modifiedAt]=asc', 'asc'];
        yield 'pages modified together, descending' => ['/_/pages?order[modifiedAt]=desc', 'desc'];
        yield 'pages with no route' => ['/_/pages?order[route.path]=asc', 'asc'];
        yield 'pages created together, in the default order' => ['/_/pages?', 'desc'];
        yield 'layouts with no pages' => ['/_/layouts?order[pageCount]=desc', 'desc'];
        yield 'page data modified together' => ['/page_data/page_datas?order[modifiedAt]=desc', 'desc'];
    }

    public function test_sorting_combines_with_search_the_template_filter_and_pagination(): void
    {
        $client = self::adminClient();
        self::createTitledPage('match c', '/c');
        self::createTitledPage('match a', '/a');
        self::createTitledPage('match b', '/b');
        self::createTitledPage('match unrouted');
        self::createTitledPage('other', '/0');
        self::createTitledPage('match template', '/1', isTemplate: true);
        $url = '/_/pages?search=match&isTemplate=false&order[route.path]=asc&perPage=3&page=';

        self::assertSame(['match a', 'match b', 'match c'], self::listed($client, $url . '1'));
        self::assertJsonNodeSame('totalItems', 4);
        self::assertSame(['match unrouted'], self::listed($client, $url . '2'));
        self::assertJsonNodeSame('totalItems', 4);
    }

    public function test_a_visitor_sorting_by_route_path_lists_only_the_pages_they_may_read(): void
    {
        $client = static::createClient();
        foreach (self::routePaths() as $title => $path) {
            self::createTitledPage($title, $path);
        }

        self::assertSame(['b page', 'a page'], self::listed($client, '/_/pages?order[route.path]=desc'));
        self::assertJsonNodeSame('totalItems', 2);
    }

    public function test_page_data_declaring_its_own_order_keeps_it_and_gains_the_bundles(): void
    {
        $client = self::adminClient();
        self::createTitledPageData(new AnnouncementPageData(), 'b', '/announcements/1', '2026-01-02 12:00:00');
        self::createTitledPageData(new AnnouncementPageData(), 'a', '/announcements/2', '2026-01-01 12:00:00');

        self::assertSame(['a', 'b'], self::listed($client, '/page_data/announcement_page_datas?order[title]=asc'));
        self::assertSame(['a', 'b'], self::listed($client, '/page_data/announcement_page_datas?order[modifiedAt]=asc'));
        self::assertSame(['b', 'a'], self::listed($client, '/page_data/announcement_page_datas?order[route.path]=asc'));
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('sortableFields')]
    public function test_a_list_names_the_fields_it_can_be_sorted_by(string $url, array $expected): void
    {
        $client = self::adminClient();
        self::listed($client, $url);

        $variables = array_filter(array_column(self::jsonNode('search.mapping'), 'variable'), static fn (string $variable): bool => str_starts_with($variable, 'order['));
        sort($variables);
        self::assertSame($expected, $variables);
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function sortableFields(): iterable
    {
        yield 'pages' => ['/_/pages', ['order[createdAt]', 'order[modifiedAt]', 'order[reference]', 'order[route.path]']];
        yield 'layouts' => ['/_/layouts', ['order[createdAt]', 'order[modifiedAt]', 'order[pageCount]', 'order[reference]']];
        yield 'routes' => ['/_/routes', ['order[createdAt]', 'order[path]']];
        yield 'page data declaring no order' => ['/page_data/page_datas', ['order[modifiedAt]', 'order[route.path]']];
        yield 'page data declaring its own order' => ['/page_data/announcement_page_datas', ['order[modifiedAt]', 'order[route.path]', 'order[title]']];
    }

    #[DataProvider('addedSortParameters')]
    public function test_an_invalid_direction_is_refused(string $url): void
    {
        $client = self::adminClient();

        self::requestJsonLd($client, 'GET', $url . '=sideways');

        self::assertResponseStatusCodeSame(422);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function addedSortParameters(): iterable
    {
        yield 'a page count' => ['/_/layouts?order[pageCount]'];
        yield 'a route path' => ['/_/pages?order[route.path]'];
        yield 'a page data field' => ['/page_data/page_datas?order[modifiedAt]'];
    }

    /**
     * @return array<string, string>
     */
    private static function modifiedTimes(): array
    {
        return ['middle' => '2026-01-02 12:00:00', 'newest' => '2026-01-03 12:00:00', 'oldest' => '2026-01-01 12:00:00'];
    }

    /**
     * @return array<string, ?string>
     */
    private static function routePaths(): array
    {
        return ['b page' => '/b', 'unrouted' => null, 'a page' => '/a'];
    }

    private static function adminClient(): Client
    {
        $client = static::createClient();
        self::loginAsAdmin($client);

        return $client;
    }

    /**
     * @return list<string>
     */
    private static function listed(Client $client, string $url, string $field = 'title'): array
    {
        self::requestJsonLd($client, 'GET', $url);

        self::assertResponseStatusCodeSame(200);

        return array_column(self::jsonNode('member'), $field);
    }

    private static function createTitledPage(string $title, ?string $path = null, string $modifiedAt = self::SAME_TIME, ?Layout $layout = null, bool $isTemplate = false): Page
    {
        $page = self::newPage($title, $isTemplate);
        if (null !== $layout) {
            $page->layout = self::getEntityManager()->getReference(Layout::class, $layout->getId());
        }

        return self::persistDated($page, $title, $path, $modifiedAt);
    }

    private static function createTitledPageData(AbstractPageData $pageData, string $title, ?string $path = null, string $modifiedAt = self::SAME_TIME): AbstractPageData
    {
        $pageData->page = self::createTitledPage('template ' . $title, isTemplate: true);
        $pageData->page = self::getEntityManager()->getReference(Page::class, $pageData->page->getId());

        return self::persistDated($pageData, $title, $path, $modifiedAt);
    }

    /**
     * @template T of AbstractPage
     *
     * @param T $page
     *
     * @return T
     */
    private static function persistDated(AbstractPage $page, string $title, ?string $path, string $modifiedAt): AbstractPage
    {
        $page->setTitle($title);
        $page->setCreatedAt(new \DateTimeImmutable(self::SAME_TIME))->setModifiedAt(new \DateTime($modifiedAt));
        $manager = self::getEntityManager();
        $manager->persist($page);
        if (null !== $path) {
            $route = self::newRoute($path);
            $route->setCreatedAt(new \DateTimeImmutable(self::SAME_TIME))->setModifiedAt(new \DateTime(self::SAME_TIME));
            $page instanceof Page ? $route->setPage($page) : $route->setPageData($page);
            $manager->persist($route);
        }
        $manager->flush();
        static::rebootKernel();

        return $page;
    }

    private static function createDatedLayout(string $reference, string $modifiedAt = self::SAME_TIME): Layout
    {
        $layout = self::newLayout($reference);
        $layout->setCreatedAt(new \DateTimeImmutable(self::SAME_TIME))->setModifiedAt(new \DateTime($modifiedAt));
        $manager = self::getEntityManager();
        $manager->persist($layout);
        $manager->flush();
        static::rebootKernel();

        return $layout;
    }
}
