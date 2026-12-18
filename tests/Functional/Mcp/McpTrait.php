<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Functional\Mcp;

use ApiPlatform\Test\Client;
use Cwa\ApiBundle\Tests\Mcp\ApiPlatformMcpSupportTrait;

trait McpTrait
{
    use ApiPlatformMcpSupportTrait;

    /**
     * @param array<string, mixed> $bundleConfig
     */
    protected static function createMcpClient(array $bundleConfig = [], string $routePrefix = ''): Client
    {
        self::skipIfApiPlatformDoesNotFitTheMcpSdk();
        static::bootKernel(['bundleConfig' => ['mcp' => ['enabled' => true]] + $bundleConfig, 'routePrefix' => $routePrefix]);

        return static::createClient();
    }

    /**
     * @param list<string> $roles
     */
    protected static function loginToMcp(Client $client, array $roles = ['ROLE_CMS_ADMIN']): void
    {
        static::addBearerToken($client, static::createUser($roles));
    }

    protected static function startMcpSession(Client $client, string $endpoint = '/mcp', string $protocolVersion = '2025-06-18'): string
    {
        $response = self::postJsonRpc($client, $endpoint, ['jsonrpc' => '2.0', 'id' => 'start', 'method' => 'initialize', 'params' => [
            'protocolVersion' => $protocolVersion,
            'capabilities' => new \stdClass(),
            'clientInfo' => ['name' => 'test', 'version' => '1'],
        ]]);
        self::assertSame(200, $response->getStatusCode(), $response->getContent(false));

        return $response->getHeaders()['mcp-session-id'][0];
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    protected static function callTool(Client $client, string $name, array $arguments = [], string $endpoint = '/mcp'): array
    {
        $session = self::startMcpSession($client, $endpoint);
        $response = self::postJsonRpc($client, $endpoint, self::toolCall($name, $arguments), $session);
        self::assertSame(200, $response->getStatusCode(), $response->getContent(false));

        return $response->toArray(false);
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    protected static function callToolSuccessfully(Client $client, string $name, array $arguments = [], string $endpoint = '/mcp'): array
    {
        $message = static::callTool($client, $name, $arguments, $endpoint);
        self::assertFalse($message['result']['isError'] ?? false, json_encode($message));
        self::assertArrayHasKey('result', $message, json_encode($message));

        return json_decode($message['result']['content'][0]['text'], true, 512, \JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed> $message
     */
    protected static function accessDenial(array $message): ?string
    {
        if (isset($message['error'])) {
            return $message['error']['message'] ?? null;
        }

        return ($message['result']['isError'] ?? false) ? ($message['result']['content'][0]['text'] ?? null) : null;
    }

    /**
     * @param array<string, mixed> $arguments
     */
    protected static function assertToolRefuses(string $expected, Client $client, string $name, array $arguments, string $endpoint = '/mcp'): void
    {
        $message = static::callTool($client, $name, $arguments, $endpoint);

        self::assertTrue($message['result']['isError'] ?? false, json_encode($message));
        self::assertStringContainsString($expected, $message['result']['content'][0]['text']);
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    protected static function toolCall(string $name, array $arguments, string $id = 'call'): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => (object) $arguments]];
    }

    /**
     * @param array<mixed>          $message
     * @param array<string, string> $headers
     */
    protected static function postJsonRpc(Client $client, string $endpoint, array $message, ?string $session = null, array $headers = []): \Symfony\Contracts\HttpClient\ResponseInterface
    {
        $headers += ['content-type' => 'application/json', 'accept' => 'application/json, text/event-stream'];
        if (null !== $session) {
            $headers['mcp-session-id'] = $session;
        }

        return $client->request('POST', $endpoint, ['headers' => $headers, 'body' => json_encode($message, \JSON_THROW_ON_ERROR)]);
    }
}
