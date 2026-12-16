<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Functional\Page;

use Cwa\ApiBundle\Tests\Functional\FunctionalTestCase;
use Cwa\ApiBundle\Tests\Functional\Trait\ApiRequestTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\JsonTrait;

final class PageDataMetadataTest extends FunctionalTestCase
{
    use ApiRequestTrait;
    use JsonTrait;

    public function test_i_can_get_all_page_data_metadata(): void
    {
        $client = static::createClient();

        self::requestJsonLd($client, 'GET', '/_/page_data_metadatas');

        self::assertResponseStatusCodeSame(200);
        self::assertJsonNodeSame('@context.properties', 'PageDataMetadata/properties');
        self::assertJsonNodeCount('member', 11);
    }

    public function test_i_can_get_a_single_page_data_endpoint(): void
    {
        $client = static::createClient();

        self::requestJsonLd($client, 'GET', '/_/page_data_metadatas/Cwa%5CApiBundle%5CTests%5CFunctional%5CTestBundle%5CEntity%5CPageDataWithComponent');

        self::assertResponseStatusCodeSame(200);
        self::assertJsonNodeCount('properties', 2);
        self::assertJsonNodeSame('properties[0].property', 'component');
        self::assertJsonNodeSame('properties[0].componentShortName', 'DummyComponent');
        self::assertJsonNodeNotExists('properties[0].componentClass');
    }
}
