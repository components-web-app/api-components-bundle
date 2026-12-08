<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Functional\HttpCache;

use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ApiRequestTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuthenticationTrait;

final class InvalidationDisabledTest extends FunctionalTestCase
{
    use ApiRequestTrait;
    use AuthenticationTrait;

    public function test_content_is_written_with_api_platforms_cache_invalidation_switched_off(): void
    {
        self::bootKernel(['httpCacheInvalidation' => false]);
        $client = self::createClient();
        self::loginAsAdmin($client);

        self::requestJsonLd($client, 'POST', '/_/layouts', ['reference' => 'primary', 'uiComponent' => 'CwaLayoutPrimary']);

        self::assertResponseStatusCodeSame(201);
    }
}
