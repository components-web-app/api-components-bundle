<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Stub;

use Symfony\Component\HttpClient\Response\MockResponse;

final class ClientMetadataStub
{
    private const array DOCUMENTS = [
        'https://claude.ai/oauth/mcp-oauth-client-metadata' => ['Claude', ['https://claude.ai/api/mcp/auth_callback']],
        'https://claude.ai/oauth/claude-code-client-metadata' => ['Claude Code', ['http://localhost/callback', 'http://127.0.0.1/callback']],
        'https://other.example/client.json' => ['Other', ['https://other.example/callback?keep=1']],
    ];

    public function __invoke(string $method, string $url): MockResponse
    {
        [$name, $redirectUris] = self::DOCUMENTS[$url] ?? [null, null];

        return null === $name
            ? new MockResponse('', ['http_code' => 404])
            : new MockResponse(json_encode(['client_id' => $url, 'client_name' => $name, 'redirect_uris' => $redirectUris, 'token_endpoint_auth_method' => 'none']));
    }
}
