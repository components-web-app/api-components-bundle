<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Functional\Mcp;

use PHPUnit\Framework\Attributes\DataProvider;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuthenticationTrait;

class DnsRebindingHostsTest extends FunctionalTestCase
{
    use AuthenticationTrait;
    use McpTrait;

    /**
     * @return iterable<string, array{?string, string, int}>
     */
    public static function hosts(): iterable
    {
        yield 'the host of the api origin' => ['https://api.example.org:8443', 'api.example.org', 200];
        yield 'a host the application allows' => ['https://api.example.org:8443', 'locked.example.com', 200];
        yield 'another host' => ['https://api.example.org:8443', 'other.example.org', 403];
        yield 'the same host with no api origin' => [null, 'api.example.org', 403];
    }

    #[DataProvider('hosts')]
    public function test_the_cwa_server_allows_the_host_of_the_api_origin_and_the_application_hosts(?string $apiOrigin, string $host, int $status): void
    {
        self::skipIfApiPlatformDoesNotFitTheMcpSdk();
        static::bootKernel(['bundleConfig' => ['mcp' => ['enabled' => true, 'api_origin' => $apiOrigin]]]);
        $client = static::createClient();
        self::loginToMcp($client);

        $response = self::postJsonRpc($client, 'http://' . $host . '/mcp', ['jsonrpc' => '2.0', 'id' => 'start', 'method' => 'initialize', 'params' => [
            'protocolVersion' => '2025-06-18',
            'capabilities' => new \stdClass(),
            'clientInfo' => ['name' => 'test', 'version' => '1'],
        ]]);

        self::assertSame($status, $response->getStatusCode(), $response->getContent(false));
    }
}
