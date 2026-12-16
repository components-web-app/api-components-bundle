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

use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Result\CallToolResult;
use Silverback\ApiComponentsBundle\Mcp\ApiResource\AddComponent;
use Silverback\ApiComponentsBundle\Mcp\ApiResource\CreateComponentGroup;
use Silverback\ApiComponentsBundle\Mcp\ApiResource\CreatePage;
use Silverback\ApiComponentsBundle\Mcp\ApiResource\GetResource;
use Silverback\ApiComponentsBundle\Mcp\ApiResource\ListChanges;
use Silverback\ApiComponentsBundle\Mcp\ApiResource\ListPages;
use Silverback\ApiComponentsBundle\Mcp\ApiResource\ListRoutes;
use Silverback\ApiComponentsBundle\Mcp\ApiResource\MoveComponent;
use Silverback\ApiComponentsBundle\Mcp\ApiResource\PublishComponent;
use Silverback\ApiComponentsBundle\Mcp\ApiResource\ReorderComponentGroup;
use Silverback\ApiComponentsBundle\Mcp\ApiResource\RestoreVersion;
use Silverback\ApiComponentsBundle\Mcp\ApiResource\SetRouteLiveAt;
use Silverback\ApiComponentsBundle\Mcp\ApiResource\SetRouteLiveUntil;
use Silverback\ApiComponentsBundle\Mcp\ApiResource\UpdateComponent;
use Symfony\Component\HttpFoundation\RequestStack;

final readonly class ToolRunner
{
    public const string STATUS_META = 'cwa.rocks/status';
    public const string IRI_META = 'cwa.rocks/iri';

    public const array NAMES = [
        ListRoutes::TOOL,
        ListPages::TOOL,
        GetResource::TOOL,
        CreatePage::TOOL,
        CreateComponentGroup::TOOL,
        AddComponent::TOOL,
        UpdateComponent::TOOL,
        PublishComponent::TOOL,
        SetRouteLiveAt::TOOL,
        SetRouteLiveUntil::TOOL,
        MoveComponent::TOOL,
        ReorderComponentGroup::TOOL,
        ListChanges::TOOL,
        RestoreVersion::TOOL,
    ];

    public function __construct(
        private RequestStack $requestStack,
        private ToolGate $gate,
    ) {
    }

    /**
     * @param array<string, mixed>           $context
     * @param \Closure(object): ToolResponse $call
     */
    public function run(object $tool, array $context, \Closure $call): CallToolResult
    {
        try {
            $this->gate->assertOpen();
            $this->refuseQueryString();
            $this->refuseUnknownArguments($tool, $context['mcp_data'] ?? []);
            $toolResponse = $call($tool);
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
