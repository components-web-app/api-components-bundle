<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Mercure;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GrantedUrlPatternTest extends TestCase
{
    #[DataProvider('topics')]
    public function test_a_topic_matches_a_pattern_as_on_the_hub(string $pattern, string $topic, bool $matches): void
    {
        self::assertSame($matches, new GrantedUrlPattern($pattern)->matches($topic));
    }

    public static function topics(): iterable
    {
        $merged = 'https://a.com/_api/(_/(?:layouts|pages)|users)/:id\\?{draft=1}?';
        yield 'a merged name' => [$merged, 'https://a.com/_api/_/pages/1', true];
        yield 'a merged name with the optional query' => [$merged, 'https://a.com/_api/_/pages/1?draft=1', true];
        yield 'a merged name with another query' => [$merged, 'https://a.com/_api/_/pages/1?draft=10', false];
        yield 'a name that is not merged' => [$merged, 'https://a.com/_api/_/routes/1', false];
        yield 'a merged name under another prefix' => [$merged, 'https://a.com/_api/pages/1', false];
        yield 'a path in the id' => [$merged, 'https://a.com/_api/_/pages/1/2', false];
        yield 'another host' => [$merged, 'https://b.com/_api/_/pages/1', false];
        yield 'an empty query' => ['https://a.com/pages/:id\\?', 'https://a.com/pages/1', true];
        yield 'a query the pattern excludes' => ['https://a.com/pages/:id\\?', 'https://a.com/pages/1?draft=1', false];
        yield 'any query when the pattern names none' => ['https://a.com/pages/:id', 'https://a.com/pages/1?draft=1', true];
        $routePaths = 'https://a.com/_api/_/routes//*\\?draft=1';
        yield 'the home route path' => [$routePaths, 'https://a.com/_api/_/routes//?draft=1', true];
        yield 'a nested route path' => [$routePaths, 'https://a.com/_api/_/routes//blog/article?draft=1', true];
        yield 'a route path with no query' => [$routePaths, 'https://a.com/_api/_/routes//blog', false];
        yield 'a route path with another query' => [$routePaths, 'https://a.com/_api/_/routes//blog?draft=10', false];
        yield 'a route that is not a path' => [$routePaths, 'https://a.com/_api/_/routes/1?draft=1', false];
    }

    #[DataProvider('wildcards')]
    public function test_a_wildcard_other_than_the_route_path_drafts_is_refused_rather_than_read_as_a_literal(string $pattern): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new GrantedUrlPattern($pattern);
    }

    public static function wildcards(): iterable
    {
        yield 'a whole host' => ['https://a.com/*'];
        yield 'another resource' => ['https://a.com/_api/_/pages//*\\?draft=1'];
        yield 'every route id' => ['https://a.com/_api/_/routes/*\\?draft=1'];
        yield 'route paths, live' => ['https://a.com/_api/_/routes//*\\?'];
        yield 'route paths, live and draft' => ['https://a.com/_api/_/routes//*\\?{draft=1}?'];
        yield 'route paths, any query' => ['https://a.com/_api/_/routes//*'];
        yield 'a second wildcard before the route paths' => ['https://a.com/*/_/routes//*\\?draft=1'];
    }
}
