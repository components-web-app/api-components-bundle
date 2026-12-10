<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Functional\Collection;

use PHPUnit\Framework\Attributes\DataProvider;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Doctrine\QueryCountingMiddleware;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ApiRequestTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuthenticationTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\CollectionTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\JsonTrait;

final class CollectionQueryParametersTest extends FunctionalTestCase
{
    use ApiRequestTrait;
    use AuthenticationTrait;
    use CollectionTrait;
    use JsonTrait;

    /**
     * @param list<string> $expected
     */
    #[DataProvider('listedResources')]
    public function test_a_collection_lists_the_query_parameters_its_listed_resource_applies(string $resourceIri, array $expected): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $collection = self::createCollection($resourceIri);

        self::requestJsonLd($client, 'GET', self::iriOf($collection));

        self::assertResponseStatusCodeSame(200);
        self::assertJsonNodeSame('_metadata.collection.queryParameters', $expected);
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function listedResources(): iterable
    {
        yield 'a resource with a search filter and client pagination' => ['/dummy_resource_with_filters', ['page', 'pagination', 'perPage', 'reference']];
        yield 'a resource with query parameters and order parameters' => ['/_/routes', ['order[createdAt]', 'order[path]', 'page', 'pageData', 'pages', 'pagination', 'perPage', 'search']];
        yield 'a resource with a boolean query parameter' => ['/_/pages', ['isTemplate', 'order[createdAt]', 'order[reference]', 'page', 'perPage', 'search']];
        yield 'a resource with no filters' => ['/component/dummy_components', ['page', 'perPage']];
        yield 'a resource with client pagination and no filters' => ['/dummy_resource_with_paginations', ['page', 'pagination', 'perPage']];
    }

    public function test_listing_the_query_parameters_adds_no_query_to_reading_a_collection(): void
    {
        $client = static::createClient();
        $collection = self::createCollection('/dummy_resource_with_paginations');
        QueryCountingMiddleware::reset();

        self::requestJsonLd($client, 'GET', self::iriOf($collection));

        self::assertResponseStatusCodeSame(200);
        self::assertJsonNodeSame('_metadata.collection.queryParameters', ['page', 'pagination', 'perPage']);
        self::assertSame(7, QueryCountingMiddleware::count());
    }
}
