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

class WarmResourcesTest extends TestCase
{
    #[DataProvider('types')]
    public function test_the_type_of_an_iri_is_the_resource_class_its_route_reads(string $prefix, string $iri, ?string $type): void
    {
        self::assertSame($type, TestWarmResources::create($prefix)->type($iri));
    }

    /**
     * @return iterable<string, array{string, string, ?string}>
     */
    public static function types(): iterable
    {
        yield 'a route' => ['/_api', '/_api/_/routes//about', ModuleRequestHeaders::ROUTE];
        yield 'a page' => ['/_api', '/_api/_/pages/p1', ModuleRequestHeaders::PAGE];
        yield 'a page with no prefix' => ['', '/_/pages/p1', ModuleRequestHeaders::PAGE];
        yield 'a layout collection' => ['/_api', '/_api/_/layouts', ModuleRequestHeaders::LAYOUT];
        yield 'a component group' => ['/_api', '/_api/_/component_groups/g1', ModuleRequestHeaders::COMPONENT_GROUP];
        yield 'a component position' => ['/_api', '/_api/_/component_positions/cp1', ModuleRequestHeaders::COMPONENT_POSITION];
        yield 'page data of a subclass' => ['/_api', '/_api/page_data/page_data/d1', ModuleRequestHeaders::PAGE_DATA];
        yield 'a component of a subclass' => ['/_api', '/_api/component/dummy_components/c1', ModuleRequestHeaders::COMPONENT];
        yield 'a resource the module preloads nothing for' => ['/_api', '/_api/_/resource_manifest//about', null];
        yield 'a path no route matches' => ['/_api', '/_api/_/layout', null];
        yield 'an IRI under another prefix' => ['/_api', '/_/pages/p1', null];
        yield 'an IRI with a query string' => ['/_api', '/_api/_/pages/p1?draft=1', ModuleRequestHeaders::PAGE];
    }

    public function test_the_route_and_manifest_iris_carry_the_import_prefix(): void
    {
        $resources = TestWarmResources::create('/_api');

        self::assertSame('/_api/_/routes//about', $resources->routeIri('/about'));
        self::assertSame('/about', $resources->routePath('/_api/_/routes//about'));
        self::assertNull($resources->routePath('/_api/_/pages/p1'));
        self::assertSame('/_api/_/resource_manifest//about', $resources->manifestIri('/about'));
    }
}
