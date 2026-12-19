<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Functional\Configuration;

use Cwa\ApiBundle\Tests\Functional\FunctionalTestCase;
use Cwa\ApiBundle\Tests\Functional\Trait\ApiRequestTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\AuthenticationTrait;
use PHPUnit\Framework\Attributes\DataProvider;

final class SeparateOutputClassTest extends FunctionalTestCase
{
    use ApiRequestTrait;
    use AuthenticationTrait;

    #[DataProvider('operations')]
    public function test_an_operation_with_a_separate_output_class_returns_it(string $method, string $path, string $url): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);

        self::requestJsonLd($client, $method, $path);

        self::assertResponseStatusCodeSame(200);
        self::assertJsonContains(['@type' => 'DummyOutput', 'url' => $url]);
    }

    public static function operations(): iterable
    {
        yield 'a read' => ['GET', '/dummy_resource_with_outputs/abc', 'https://example.com/abc'];
        yield 'an action with no body' => ['POST', '/dummy_resource_with_outputs/abc/start', 'https://example.com/started/abc'];
    }
}
