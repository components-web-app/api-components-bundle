<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Mcp;

use Cwa\ApiBundle\Mcp\ApiResource\AddComponent;
use Cwa\ApiBundle\Mcp\ApiResource\CreateComponentGroup;
use Cwa\ApiBundle\Mcp\ApiResource\CreatePage;
use Cwa\ApiBundle\Mcp\ApiResource\CreatePageData;
use Cwa\ApiBundle\Mcp\ApiResource\GetResource;
use Cwa\ApiBundle\Mcp\ApiResource\ListChanges;
use Cwa\ApiBundle\Mcp\ApiResource\ListPageDataTypes;
use Cwa\ApiBundle\Mcp\ApiResource\ListPages;
use Cwa\ApiBundle\Mcp\ApiResource\ListRoutes;
use Cwa\ApiBundle\Mcp\ApiResource\MoveComponent;
use Cwa\ApiBundle\Mcp\ApiResource\PublishComponent;
use Cwa\ApiBundle\Mcp\ApiResource\ReorderComponentGroup;
use Cwa\ApiBundle\Mcp\ApiResource\RestoreVersion;
use Cwa\ApiBundle\Mcp\ApiResource\SetRouteLiveAt;
use Cwa\ApiBundle\Mcp\ApiResource\SetRouteLiveUntil;
use Cwa\ApiBundle\Mcp\ApiResource\UpdateComponent;
use Cwa\ApiBundle\Mcp\ApiResource\UpdatePage;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Result\CallToolResult;
use Symfony\Component\HttpFoundation\RequestStack;

final readonly class ToolRunner
{
    public const string STATUS_META = 'cwa.rocks/status';
    public const string IRI_META = 'cwa.rocks/iri';

    public const array NAMES = [
        ListRoutes::TOOL,
        ListPages::TOOL,
        ListPageDataTypes::TOOL,
        GetResource::TOOL,
        CreatePage::TOOL,
        CreatePageData::TOOL,
        CreateComponentGroup::TOOL,
        AddComponent::TOOL,
        UpdateComponent::TOOL,
        UpdatePage::TOOL,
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
