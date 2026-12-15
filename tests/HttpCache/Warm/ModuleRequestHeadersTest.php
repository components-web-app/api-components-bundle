<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\HttpCache\Warm;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\HttpCache\Warm\ModuleRequestHeaders;

class ModuleRequestHeadersTest extends TestCase
{
    private const string NEXT = '/componentGroups/*/componentPositions/*/component';

    #[DataProvider('preloads')]
    public function test_the_preload_is_the_modules_for_the_resource_type(?string $type, ?string $preload): void
    {
        self::assertSame($preload, ModuleRequestHeaders::preload($type));
    }

    /**
     * @return iterable<string, array{?string, ?string}>
     */
    public static function preloads(): iterable
    {
        $next = self::NEXT;

        yield 'a route' => [ModuleRequestHeaders::ROUTE, '/page/layout' . $next . $next . ',/page' . $next . $next . ',/pageData/page/layout' . $next . $next . ',/pageData/page' . $next . $next];
        yield 'a page' => [ModuleRequestHeaders::PAGE, '/layout' . $next . $next . ',' . $next . $next];
        yield 'a layout' => [ModuleRequestHeaders::LAYOUT, $next . $next];
        yield 'page data' => [ModuleRequestHeaders::PAGE_DATA, '/page/layout' . $next . $next . ',/page' . $next . $next];
        yield 'a component group' => [ModuleRequestHeaders::COMPONENT_GROUP, '/componentPositions/*/component' . $next . $next];
        yield 'a component position' => [ModuleRequestHeaders::COMPONENT_POSITION, '/component' . $next . $next];
        yield 'a component' => [ModuleRequestHeaders::COMPONENT, $next];
        yield 'anything else' => [null, null];
    }

    #[DataProvider('pathHeaders')]
    public function test_the_path_header_encodes_only_non_ascii_characters_so_it_matches_the_modules_cache_key(string $path, string $header): void
    {
        self::assertSame($header, ModuleRequestHeaders::path($path));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function pathHeaders(): iterable
    {
        yield 'an ASCII path' => ['/about/us', '/about/us'];
        yield 'an accent' => ['/café/menu', '/caf%C3%A9/menu'];
        yield 'several runs of other letters' => ['/łódź', '/%C5%82%C3%B3d%C5%BA'];
        yield 'an emoji' => ['/🎉', '/%F0%9F%8E%89'];
        yield 'an encoded sequence beside other letters' => ['/日本/a%2520b', '/%E6%97%A5%E6%9C%AC/a%2520b'];
        yield 'a percent sign before an accent' => ['/50%é', '/50%%C3%A9'];
        yield 'a page data IRI' => ['/_api/page_data/conference_data/d1', '/_api/page_data/conference_data/d1'];
    }
}
