<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Mcp;

use Mcp\Schema\JsonRpc\Error;
use Mcp\Schema\JsonRpc\Request;
use Mcp\Schema\JsonRpc\Response;
use Mcp\Schema\Request\CallToolRequest;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Server\Handler\Request\RequestHandlerInterface;
use Mcp\Server\Session\SessionInterface;
use Psr\Log\LoggerInterface;
use Silverback\ApiComponentsBundle\Mcp\State\ToolStateProcessor;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * @implements RequestHandlerInterface<mixed>
 */
final readonly class LoggedToolHandler implements RequestHandlerInterface
{
    /**
     * @param RequestHandlerInterface<mixed> $decorated
     */
    public function __construct(
        private RequestHandlerInterface $decorated,
        private TokenStorageInterface $tokenStorage,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function supports(Request $request): bool
    {
        return $this->decorated->supports($request);
    }

    public function handle(Request $request, SessionInterface $session): Response|Error
    {
        if (!$request instanceof CallToolRequest || !\in_array($request->name, ContentTools::NAMES, true)) {
            return $this->decorated->handle($request, $session);
        }

        $status = 'failed';
        $iri = null;
        try {
            $response = $this->decorated->handle($request, $session);
            $status = 'refused';
            if ($response instanceof Response && $response->result instanceof CallToolResult) {
                $status = $response->result->meta[ToolStateProcessor::STATUS_META] ?? null;
                $iri = $response->result->meta[ToolStateProcessor::IRI_META] ?? null;
            }

            return $response;
        } finally {
            $this->logger?->info('MCP tool call', [
                'user' => $this->tokenStorage->getToken()?->getUserIdentifier(),
                'tool' => $request->name,
                'iri' => $iri,
                'status' => $status,
            ]);
        }
    }
}
