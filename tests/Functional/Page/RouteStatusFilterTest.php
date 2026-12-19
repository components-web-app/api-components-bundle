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

use ApiPlatform\Test\Client;
use Cwa\ApiBundle\Entity\Core\AbstractPage;
use Cwa\ApiBundle\Entity\Core\Page;
use Cwa\ApiBundle\Tests\Functional\FunctionalTestCase;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\PageData;
use Cwa\ApiBundle\Tests\Functional\Trait\ApiRequestTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\AuthenticationTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\JsonTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\SiteTrait;
use PHPUnit\Framework\Attributes\DataProvider;

final class RouteStatusFilterTest extends FunctionalTestCase
{
    use ApiRequestTrait;
    use AuthenticationTrait;
    use JsonTrait;
    use SiteTrait;

    private const array EXPECTED = [
        'live' => ['child of live', 'child of unrouted', 'live', 'live until later'],
        'scheduled' => ['child of scheduled', 'scheduled', 'scheduled until later'],
        'not_live' => ['child of not live', 'not live', 'not live and ended', 'scheduled child of not live'],
        'ended' => ['child of ended', 'ended', 'scheduled child of ended'],
        'no_route' => ['child with no route', 'unrouted'],
        'public_without_route' => ['public'],
    ];

    /**
     * @param list<string> $expected
     */
    #[DataProvider('statuses')]
    public function test_pages_are_filtered_by_the_status_their_route_has_with_its_ancestors(string $status, array $expected): void
    {
        $client = self::adminClient();
        self::createEveryStatus(static fn (string $title): Page => self::newPage($title));
        self::persistAndFlush(
            self::newPage('template', true),
            $routed = self::newPage('routed template', true),
            self::newRoute('/template')->setPage($routed),
        );

        self::assertSame($expected, self::listed($client, '/_/pages?perPage=50&routeStatus=' . $status));
        self::assertJsonNodeSame('totalItems', \count($expected));
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('statuses')]
    public function test_page_data_is_filtered_by_the_status_its_route_has_with_its_ancestors(string $status, array $expected): void
    {
        $client = self::adminClient();
        $template = self::newPage('template', true);
        self::getEntityManager()->persist($template->setCreatedAt(new \DateTimeImmutable())->setModifiedAt(new \DateTime()));
        self::createEveryStatus(static function () use ($template): PageData {
            $pageData = new PageData();
            $pageData->page = $template;

            return $pageData;
        });

        self::assertSame($expected, self::listed($client, '/page_data/page_datas?perPage=50&routeStatus=' . $status));
        self::assertJsonNodeSame('totalItems', \count($expected));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function statuses(): iterable
    {
        foreach (self::EXPECTED as $status => $titles) {
            yield $status => [$status, $titles];
        }
    }

    public function test_the_status_combines_with_search_sorting_and_pagination(): void
    {
        $client = self::adminClient();
        self::createEveryStatus(static fn (string $title): Page => self::newPage($title));
        $url = '/_/pages?routeStatus=live&search=child&order[reference]=desc&perPage=1&page=';

        self::assertSame(['child of unrouted'], self::listed($client, $url . '1'));
        self::assertJsonNodeSame('totalItems', 2);
        self::assertSame(['child of live'], self::listed($client, $url . '2'));
    }

    #[DataProvider('refusedQueries')]
    public function test_anything_but_one_known_status_is_refused(string $query): void
    {
        $client = self::adminClient();

        self::requestJsonLd($client, 'GET', '/_/pages?' . $query);
        self::assertResponseStatusCodeSame(422);

        self::requestJsonLd($client, 'GET', '/page_data/page_datas?' . $query);
        self::assertResponseStatusCodeSame(422);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refusedQueries(): iterable
    {
        yield 'an unknown status' => ['routeStatus=published'];
        yield 'another case' => ['routeStatus=Live'];
        yield 'an empty status' => ['routeStatus='];
        yield 'a list of statuses' => ['routeStatus[]=live'];
    }

    public function test_a_visitor_learns_nothing_the_unfiltered_list_does_not_show(): void
    {
        $client = static::createClient();
        self::createEveryStatus(static fn (string $title): Page => self::newPage($title));
        self::requestJsonLd($client, 'GET', '/_/pages?perPage=50');
        $visible = array_column(self::jsonNode('member'), 'reference');
        sort($visible);

        self::assertSame(self::EXPECTED['live'], $visible);
        foreach (self::EXPECTED as $status => $titles) {
            self::assertSame('live' === $status ? $titles : [], self::listed($client, '/_/pages?perPage=50&routeStatus=' . $status));
        }
    }

    public function test_both_lists_name_the_filter(): void
    {
        $client = self::adminClient();

        foreach (['/_/pages', '/page_data/page_datas'] as $url) {
            self::requestJsonLd($client, 'GET', $url);
            self::assertContains('routeStatus', array_column(self::jsonNode('search.mapping'), 'variable'));
        }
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
    private static function listed(Client $client, string $url): array
    {
        self::requestJsonLd($client, 'GET', $url);
        self::assertResponseStatusCodeSame(200);
        $titles = array_column(self::jsonNode('member'), 'title');
        sort($titles);

        return $titles;
    }

    /**
     * @param callable(string): AbstractPage $new
     */
    private static function createEveryStatus(callable $new): void
    {
        $past = new \DateTimeImmutable('-2 days');
        $recent = new \DateTimeImmutable('-1 day');
        $future = new \DateTimeImmutable('+1 day');
        $later = new \DateTimeImmutable('+2 days');
        $rows = [
            'live' => [$past, null, null],
            'live until later' => [$past, $later, null],
            'scheduled' => [$future, null, null],
            'scheduled until later' => [$future, $later, null],
            'not live' => [null, null, null],
            'not live and ended' => [null, $recent, null],
            'ended' => [$past, $recent, null],
            'unrouted' => [false, null, null],
            'public' => [false, null, null],
            'child of live' => [$past, null, 'live'],
            'child of scheduled' => [$past, null, 'scheduled'],
            'child of not live' => [$past, null, 'not live'],
            'child of ended' => [$past, null, 'ended'],
            'child of unrouted' => [$past, null, 'unrouted'],
            'child with no route' => [false, null, 'live'],
            'scheduled child of not live' => [$future, null, 'not live'],
            'scheduled child of ended' => [$future, null, 'ended'],
        ];
        $entities = $pages = [];
        foreach ($rows as $title => [$liveAt, $liveUntil, $parent]) {
            $entities[] = $page = $pages[$title] = $new($title)->setTitle($title);
            $page->isReachableWithoutRoute = 'public' === $title;
            if (null !== $parent) {
                $pages[$parent] instanceof Page ? $page->setParentPage($pages[$parent]) : $page->setParentPageData($pages[$parent]);
            }
            if (false !== $liveAt) {
                $route = self::newRoute('/' . str_replace(' ', '-', $title))->setLiveAt($liveAt)->setLiveUntil($liveUntil);
                $entities[] = $page instanceof Page ? $route->setPage($page) : $route->setPageData($page);
            }
        }
        self::persistAndFlush(...$entities);
    }
}
