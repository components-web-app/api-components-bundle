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
use Mcp\Schema\Result\CallToolResult;
use Silverback\ApiComponentsBundle\Entity\Core\Page;
use Silverback\ApiComponentsBundle\Entity\Core\Route;
use Silverback\ApiComponentsBundle\Mcp\ApiResource\GetResource;
use Silverback\ApiComponentsBundle\Mcp\ApiResource\ListPages;
use Silverback\ApiComponentsBundle\Mcp\ApiResource\ListRoutes;
use Silverback\ApiComponentsBundle\Mcp\ContentApi;
use Silverback\ApiComponentsBundle\Mcp\ContentIriResolver;
use Silverback\ApiComponentsBundle\Mcp\ToolResponse;
use Silverback\ApiComponentsBundle\Mcp\ToolRunner;

/**
 * @implements ProcessorInterface<object, CallToolResult>
 */
final readonly class ReadToolsProcessor implements ProcessorInterface
{
    public function __construct(
        private ToolRunner $runner,
        private ContentApi $contentApi,
        private ContentIriResolver $iriResolver,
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
        return $this->contentApi->get($this->iriResolver->collection($class), array_filter($query, static fn (string|int|null $value): bool => null !== $value));
    }

    private function getResource(GetResource $tool): ToolResponse
    {
        $this->iriResolver->assertItem($tool->iri);

        return $this->contentApi->get($tool->iri);
    }
}
