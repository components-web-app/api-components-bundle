<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Mcp\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Result\CallToolResult;
use Silverback\ApiComponentsBundle\Mcp\ContentTools;
use Silverback\ApiComponentsBundle\Mcp\ToolGate;
use Silverback\ApiComponentsBundle\Mcp\ToolRefusedException;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * @implements ProcessorInterface<object, CallToolResult>
 */
final readonly class ToolStateProcessor implements ProcessorInterface
{
    public const string STATUS_META = 'cwa.rocks/status';
    public const string IRI_META = 'cwa.rocks/iri';

    public function __construct(
        private ContentTools $contentTools,
        private RequestStack $requestStack,
        private ToolGate $gate,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): CallToolResult
    {
        try {
            $this->gate->assertOpen();
            $this->refuseQueryString();
            $this->refuseUnknownArguments($data, $context['mcp_data'] ?? []);
            $toolResponse = $this->contentTools->call($data);
        } catch (ToolRefusedException $exception) {
            return self::result($exception->getMessage(), $exception->status, $exception->iri, true);
        }

        $response = $toolResponse->response;
        $content = (string) $response->getContent();

        return self::result($content, $response->getStatusCode(), json_decode($content, true)['@id'] ?? null, !$response->isSuccessful(), $toolResponse->notes);
    }

    private function refuseQueryString(): void
    {
        if ([] !== ($this->requestStack->getMainRequest()?->query->all() ?? [])) {
            throw new ToolRefusedException('The MCP endpoint takes no query string.', 400);
        }
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function refuseUnknownArguments(object $tool, array $arguments): void
    {
        $unknown = array_keys(array_diff_key($arguments, get_object_vars($tool)));
        if ([] !== $unknown) {
            throw new ToolRefusedException(\sprintf('These arguments are not accepted: %s.', implode(', ', $unknown)));
        }
    }

    /**
     * @param list<string> $notes
     */
    private static function result(string $text, int $status, ?string $iri, bool $isError, array $notes = []): CallToolResult
    {
        return new CallToolResult(array_map(static fn (string $content): TextContent => new TextContent($content), [$text, ...$notes]), $isError, null, [self::STATUS_META => $status, self::IRI_META => $iri]);
    }
}
