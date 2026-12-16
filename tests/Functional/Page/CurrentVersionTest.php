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
use Cwa\ApiBundle\Tests\Functional\Trait\JsonTrait;
use PHPUnit\Framework\Attributes\DataProvider;

final class CurrentVersionTest extends FunctionalTestCase
{
    use JsonTrait;

    #[DataProvider('documentationFormats')]
    public function test_i_can_detect_the_api_version(string $format): void
    {
        static::createClient()->request('GET', '/docs', ['headers' => ['accept' => $format, 'content-type' => $format]]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame('1.0.0', self::jsonNode('info.version'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function documentationFormats(): iterable
    {
        yield 'JSON' => ['application/json'];
        yield 'OpenAPI JSON' => ['application/vnd.openapi+json'];
        yield 'JSON-LD' => ['application/ld+json'];
    }
}
