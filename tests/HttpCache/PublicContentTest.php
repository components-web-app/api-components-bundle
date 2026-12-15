<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\HttpCache;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Entity\Core\Page;
use Silverback\ApiComponentsBundle\HttpCache\PublicContent;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\PageData;

/**
 * @phpstan-import-type PageRow from PublicContent
 */
class PublicContentTest extends TestCase
{
    /**
     * @return iterable<string, array{array<string, array<string, mixed>>, list<string>, list<string>}>
     */
    public static function provideSites(): iterable
    {
        yield 'a live route reaches its page and every ancestor' => [
            ['section' => [], 'parent' => ['parent' => 'section'], 'child' => ['parent' => 'parent', 'routePath' => '/child', 'routeIsLive' => true], 'sibling' => ['parent' => 'parent']],
            ['section', 'parent', 'child'],
            ['/child'],
        ];
        yield 'a route that is not live reaches nothing' => [['page' => ['routePath' => '/page']], [], []];
        yield 'a route behind route security reaches nothing' => [['page' => ['routePath' => '/page', 'routeIsLive' => true, 'routeIsRestricted' => true]], [], []];
        yield 'a routed ancestor that is not live hides every route below it, past one with no route' => [
            ['top' => ['routePath' => '/top'], 'middle' => ['parent' => 'top'], 'child' => ['parent' => 'middle', 'routePath' => '/child', 'routeIsLive' => true]],
            [],
            [],
        ];
        yield 'an ancestor behind route security does not hide a live route below it, which reaches it' => [
            ['top' => ['routePath' => '/top', 'routeIsLive' => true, 'routeIsRestricted' => true], 'child' => ['parent' => 'top', 'routePath' => '/child', 'routeIsLive' => true]],
            ['top', 'child'],
            ['/child'],
        ];
        yield 'page data whose own route is behind route security is hidden, though its child reaches its parent and template' => [
            ['section' => [], 'template' => [], 'data' => ['class' => PageData::class, 'parent' => 'section', 'template' => 'template', 'routePath' => '/data', 'routeIsLive' => true, 'routeIsRestricted' => true], 'child' => ['parent' => 'data', 'routePath' => '/child', 'routeIsLive' => true]],
            ['section', 'template', 'child'],
            ['/child'],
        ];
        yield 'reachable page data reaches its template, but not the template\'s parent' => [
            ['section' => [], 'template' => ['parent' => 'section'], 'data' => ['class' => PageData::class, 'template' => 'template', 'routePath' => '/data', 'routeIsLive' => true]],
            ['template', 'data'],
            ['/data'],
        ];
        yield 'page data reached through its child reaches its template' => [
            ['template' => [], 'data' => ['class' => PageData::class, 'template' => 'template'], 'child' => ['parent' => 'data', 'routePath' => '/child', 'routeIsLive' => true]],
            ['template', 'data', 'child'],
            ['/child'],
        ];
        yield 'a flagged page with no route and no routed ancestor is public' => [['parent' => [], 'page' => ['parent' => 'parent', 'isReachableWithoutRoute' => true]], ['parent', 'page'], []];
        yield 'a flagged page with no route below a live one is public' => [
            ['top' => ['routePath' => '/top', 'routeIsLive' => true], 'page' => ['parent' => 'top', 'isReachableWithoutRoute' => true]],
            ['top', 'page'],
            ['/top'],
        ];
        yield 'a flagged page with no route below one that is not live is not public' => [
            ['top' => ['routePath' => '/top'], 'page' => ['parent' => 'top', 'isReachableWithoutRoute' => true]],
            [],
            [],
        ];
        yield 'the flag is ignored on a page with a route' => [['page' => ['routePath' => '/page', 'isReachableWithoutRoute' => true]], [], []];
        yield 'pages that are each other\'s parent' => [
            ['one' => ['parent' => 'two', 'routePath' => '/one', 'routeIsLive' => true], 'two' => ['parent' => 'one']],
            ['one', 'two'],
            ['/one'],
        ];
        yield 'a parent and a template that no longer exist' => [
            ['page' => ['class' => PageData::class, 'parent' => 'gone', 'template' => 'gone', 'routePath' => '/page', 'routeIsLive' => true]],
            ['page'],
            ['/page'],
        ];
    }

    /**
     * @param array<string, array<string, mixed>> $pages
     * @param list<string>                        $publicPages
     * @param list<string>                        $publicRoutes
     */
    #[DataProvider('provideSites')]
    public function test_what_is_public_when(array $pages, array $publicPages, array $publicRoutes): void
    {
        $content = self::content($pages);
        $nothing = self::content([]);

        self::assertEqualsCanonicalizing($publicPages, array_keys($content->pagesNotIn($nothing)));
        self::assertSame($publicRoutes, array_values(array_column($content->routesNotIn($nothing), 'path')));
    }

    public function test_pages_and_routes_are_returned_by_page_id_with_the_class_of_the_page(): void
    {
        $content = self::content(['data' => ['class' => PageData::class, 'routePath' => '/data', 'routeIsLive' => true]]);

        self::assertSame(['data' => PageData::class], $content->pagesNotIn(self::content([])));
        self::assertSame(['data' => ['class' => PageData::class, 'path' => '/data']], $content->routesNotIn(self::content([])));
    }

    public function test_what_is_still_public_is_not_a_difference(): void
    {
        $about = ['routePath' => '/about', 'routeIsLive' => true, 'layout' => 'main'];
        $shop = ['routePath' => '/shop', 'routeIsLive' => true, 'layout' => 'shop'];
        $news = ['routePath' => '/news', 'routeIsLive' => true, 'layout' => 'main'];
        $before = self::content(['about' => $about, 'shop' => $shop, 'news' => $news]);
        $after = self::content(['about' => $about, 'shop' => ['routeIsLive' => false] + $shop, 'news' => ['routeIsLive' => false] + $news]);

        self::assertSame(['shop', 'news'], array_keys($before->pagesNotIn($after)));
        self::assertSame(['shop', 'news'], array_keys($before->routesNotIn($after)));
        self::assertSame(['shop'], $before->layoutsNotIn($after));
        self::assertSame([], $after->pagesNotIn($before));
        self::assertSame([], $after->routesNotIn($before));
        self::assertSame([], $after->layoutsNotIn($before));
    }

    public function test_a_layout_is_public_through_a_template_that_only_page_data_reaches(): void
    {
        $content = self::content(['template' => ['layout' => 'main'], 'data' => ['class' => PageData::class, 'template' => 'template', 'routePath' => '/data', 'routeIsLive' => true], 'other' => ['layout' => 'other']]);

        self::assertSame(['main'], $content->layoutsNotIn(self::content([])));
    }

    /**
     * @param array<string, array<string, mixed>> $pages
     */
    private static function content(array $pages): PublicContent
    {
        return new PublicContent(array_map(static fn (array $page): array => [
            'liveAt' => ($page['routeIsLive'] ?? false) ? new \DateTimeImmutable('2000-01-01T00:00:00+00:00') : null,
        ] + array_diff_key($page, ['routeIsLive' => true]) + [
            'class' => Page::class,
            'parent' => null,
            'template' => null,
            'layout' => null,
            'routePath' => null,
            'liveUntil' => null,
            'routeIsRestricted' => false,
            'isReachableWithoutRoute' => false,
        ], $pages));
    }
}
