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
use Silverback\ApiComponentsBundle\Mercure\SubscribeUrlPatterns;

final class SubscribeUrlPatternsTest extends TestCase
{
    /**
     * @param list<string> $paths
     * @param list<string> $expected
     */
    #[DataProvider('paths')]
    public function test_the_patterns_of(array $paths, array $expected): void
    {
        self::assertSame(
            array_map(static fn (string $pattern): string => 'https://example.com' . $pattern . '\\?', $expected),
            SubscribeUrlPatterns::create('https://example.com', $paths, '\\?'),
        );
    }

    public static function paths(): iterable
    {
        yield 'no path' => [[], []];
        yield 'one path, which has nothing to merge with' => [['/_api/_/layouts/:id'], ['/_api/_/layouts/:id']];
        yield 'paths under an import prefix' => [
            ['/_api/_/layouts/:id', '/_api/component/links/:id', '/_api/_/pages/:id'],
            ['/_api/(_/(?:layouts|pages)|component/(?:links))/:id'],
        ];
        yield 'paths with no import prefix' => [
            ['/_/layouts/:id', '/_/pages/:id', '/component/links/:id'],
            ['/(_/(?:layouts|pages)|component/(?:links))/:id'],
        ];
        yield 'paths that share their whole prefix' => [['/_api/component/links/:id', '/_api/component/cards/:id'], ['/_api/component/(links|cards)/:id']];
        yield 'top-level paths beside prefixed ones' => [
            ['/_api/_/layouts/:id', '/_api/orders/:id', '/_api/users/:id'],
            ['/_api/(_/(?:layouts)|orders|users)/:id'],
        ];
        yield 'a deeper path after a top-level one' => [['/users/:id', '/_api/_/layouts/:id'], ['/(users|_api/_/(?:layouts))/:id']];
        yield 'a top-level path after a deeper one with the same first segment' => [['/shop/eu/orders/:id', '/shop/:id'], ['/(shop/eu/(?:orders)|shop)/:id']];
        yield 'a numeric prefix' => [['/1/links/:id', '/2/links/:id'], ['/(1/(?:links)|2/(?:links))/:id']];
        yield 'variables with other names' => [['/_/layouts/:uuid', '/_/pages/:page_id2'], ['/_/(layouts|pages)/:id']];
        yield 'a dot is escaped in the group and literal before it' => [['/v1.0/a.b/:id', '/v1.0/c.d/e-f/:id'], ['/v1.0/(a\\.b|c\\.d/(?:e-f))/:id']];
        yield 'one ordinary path keeps its place beside an unusual one' => [['/a/:id/b', '/links/:id'], ['/a/:id/b', '/links/:id']];
        foreach ([
            'several variables' => '/shops/:shop/orders/:id',
            'a suffix after the variable' => '/orders/:id/lines',
            'an extension after the variable' => '/orders/:id.json',
            'no variable' => '/orders',
            'only a variable' => '/:id',
            'a variable name the hub refuses' => '/orders/:_id',
            'a non-ASCII character' => '/commandés/:id',
            'a percent-encoded character' => '/a%20b/:id',
            'a regular expression character' => '/a|b/:id',
            'a parent segment' => '/a/../b/:id',
            'a current segment' => '/a/./b/:id',
            'an empty segment' => '/a//b/:id',
            'a trailing newline' => "/orders/:id\n",
            'no leading slash' => 'orders/:id',
        ] as $shape => $path) {
            yield $shape . ' keeps its own pattern' => [['/_/layouts/:id', $path, '/_/pages/:id'], ['/_/(layouts|pages)/:id', $path]];
        }
    }
}
