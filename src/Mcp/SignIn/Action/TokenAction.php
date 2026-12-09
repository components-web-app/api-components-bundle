<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Mcp\SignIn\Action;

use Silverback\ApiComponentsBundle\Mcp\SignIn\OAuth\AssistantOAuthServer;
use Silverback\ApiComponentsBundle\Mcp\SignIn\RequestLimiter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class TokenAction
{
    public function __construct(
        private RequestLimiter $limiter,
        private AssistantOAuthServer $server,
    ) {
    }

    public function __invoke(Request $request): Response
    {
        $clientId = $request->request->all()['client_id'] ?? null;
        $this->limiter->consume($request, 'client:' . (\is_string($clientId) ? $clientId : ''));
        $response = $this->server->issueTokens(array_filter($request->request->all(), is_string(...)));

        return new Response((string) $response->getBody(), $response->getStatusCode(), $response->getHeaders());
    }
}
