<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Mcp\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Cwa\ApiBundle\Entity\Core\AbstractPageData;
use Cwa\ApiBundle\Entity\Core\Page;
use Cwa\ApiBundle\Entity\Core\Route;
use Cwa\ApiBundle\Mcp\ApiResource\GetResource;
use Cwa\ApiBundle\Mcp\ApiResource\ListPageDataTypes;
use Cwa\ApiBundle\Mcp\ApiResource\ListPages;
use Cwa\ApiBundle\Mcp\ApiResource\ListRoutes;
use Cwa\ApiBundle\Mcp\ContentApi;
use Cwa\ApiBundle\Mcp\ContentIriResolver;
use Cwa\ApiBundle\Mcp\PageDataTypes;
use Cwa\ApiBundle\Mcp\SiteLinks;
use Cwa\ApiBundle\Mcp\ToolResponse;
use Cwa\ApiBundle\Mcp\ToolRunner;
use Mcp\Schema\Result\CallToolResult;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * @implements ProcessorInterface<object, CallToolResult>
 */
final readonly class ReadToolsProcessor implements ProcessorInterface
{
    public function __construct(
        private ToolRunner $runner,
        private ContentApi $contentApi,
        private ContentIriResolver $iriResolver,
        private PageDataTypes $pageDataTypes,
        private SiteLinks $siteLinks,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): CallToolResult
    {
        return $this->runner->run($data, $context, $this->call(...));
    }

    public function call(object $tool): ToolResponse
    {
        return match (true) {
            $tool instanceof ListRoutes => $this->list(Route::class, ['search' => $tool->search, 'page' => $tool->page]),
            $tool instanceof ListPages => $this->list(Page::class, ['search' => $tool->search, 'isTemplate' => null === $tool->isTemplate ? null : (int) $tool->isTemplate, 'page' => $tool->page]),
            $tool instanceof ListPageDataTypes => new ToolResponse(new JsonResponse($this->pageDataTypes->describe())),
            $tool instanceof GetResource => $this->getResource($tool),
            default => throw new \LogicException(\sprintf('%s is not a read tool.', $tool::class)),
        };
    }

    /**
     * @param class-string                   $class
     * @param array<string, string|int|null> $query
     */
    private function list(string $class, array $query): ToolResponse
    {
        return $this->siteLinks->withSiteAddress($this->contentApi->get($this->iriResolver->collection($class), array_filter($query, static fn (string|int|null $value): bool => null !== $value)));
    }

    private function getResource(GetResource $tool): ToolResponse
    {
        $this->iriResolver->assertItem($tool->iri);

        $response = $this->contentApi->get($tool->iri);

        return $this->iriResolver->isItem($tool->iri, [Route::class, Page::class, AbstractPageData::class]) ? $this->siteLinks->withSiteAddress($response) : $response;
    }
}
