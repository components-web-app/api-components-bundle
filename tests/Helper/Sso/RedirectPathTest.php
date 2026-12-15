<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Helper\Sso;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Helper\Sso\RedirectPath;

final class RedirectPathTest extends TestCase
{
    /**
     * @return iterable<string, array{mixed, bool}>
     */
    public static function paths(): iterable
    {
        yield 'the root' => ['/', true];
        yield 'a path' => ['/admin/pages', true];
        yield 'a path with a query' => ['/admin?tab=2&x=%20', true];
        yield 'a path with a colon' => ['/a:b', true];
        yield 'unicode' => ["/caf\u{e9}", true];
        yield 'the longest path' => ['/' . str_repeat('a', RedirectPath::MAX_LENGTH - 1), true];
        yield 'a path one too long' => ['/' . str_repeat('a', RedirectPath::MAX_LENGTH), false];
        yield 'null' => [null, false];
        yield 'an array' => [['/'], false];
        yield 'empty' => ['', false];
        yield 'relative' => ['admin', false];
        yield 'protocol-relative' => ['//evil.example', false];
        yield 'a backslash after the slash' => ['/\\evil.example', false];
        yield 'a backslash later' => ['/a\\b', false];
        yield 'a fragment' => ['/a#b', false];
        yield 'a space' => ['/a b', false];
        yield 'a tab' => ["/a\tb", false];
        yield 'a newline' => ["/a\nb", false];
        yield 'a carriage return' => ["/a\rb", false];
        yield 'a nul byte' => ["/a\0b", false];
        yield 'delete' => ["/a\x7fb", false];
        yield 'invalid utf-8' => ["/a\xffb", false];
        yield 'a non-breaking space' => ["/a\u{a0}b", false];
        yield 'an absolute url' => ['https://evil.example/', false];
        yield 'a scheme after the slash' => ['/https://evil.example', true];
        yield 'an unparseable path' => ['/:80', false];
    }

    #[DataProvider('paths')]
    public function test_only_a_plain_internal_path_is_kept(mixed $path, bool $isKept): void
    {
        self::assertSame($isKept, RedirectPath::isPlainInternalPath($path));
        self::assertSame($isKept ? $path : '/fallback', RedirectPath::normalise($path, '/fallback'));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function apiPaths(): iterable
    {
        yield 'the prefix' => ['/_api', false];
        yield 'a path under the prefix' => ['/_api/me', false];
        yield 'a query on the prefix' => ['/_api?x=1', false];
        yield 'a path that only starts like the prefix' => ['/_apiary', true];
        yield 'another path' => ['/admin', true];
    }

    #[DataProvider('apiPaths')]
    public function test_a_path_into_the_api_is_never_kept(string $path, bool $isKept): void
    {
        self::assertSame($isKept, RedirectPath::isPlainInternalPath($path, '/_api'));
    }
}
