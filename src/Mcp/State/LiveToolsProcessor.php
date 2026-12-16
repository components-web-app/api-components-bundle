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
use Silverback\ApiComponentsBundle\Entity\Core\AbstractComponent;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentGroup;
use Silverback\ApiComponentsBundle\Entity\Core\Route;
use Silverback\ApiComponentsBundle\Mcp\ApiResource\MoveComponent;
use Silverback\ApiComponentsBundle\Mcp\ApiResource\PublishComponent;
use Silverback\ApiComponentsBundle\Mcp\ApiResource\ReorderComponentGroup;
use Silverback\ApiComponentsBundle\Mcp\ApiResource\SetRouteLiveAt;
use Silverback\ApiComponentsBundle\Mcp\ApiResource\SetRouteLiveUntil;
use Silverback\ApiComponentsBundle\Mcp\ContentApi;
use Silverback\ApiComponentsBundle\Mcp\ContentIriResolver;
use Silverback\ApiComponentsBundle\Mcp\LiveChanges;
use Silverback\ApiComponentsBundle\Mcp\PublishableComponents;
use Silverback\ApiComponentsBundle\Mcp\ToolRefusedException;
use Silverback\ApiComponentsBundle\Mcp\ToolResponse;
use Silverback\ApiComponentsBundle\Mcp\ToolRunner;
use Silverback\ApiComponentsBundle\Serializer\Normalizer\PublishableNormalizer;

/**
 * @implements ProcessorInterface<object, CallToolResult>
 */
final readonly class LiveToolsProcessor implements ProcessorInterface
{
    private const string NOW = 'now';

    public function __construct(
        private ToolRunner $runner,
        private ContentApi $contentApi,
        private ContentIriResolver $iriResolver,
        private PublishableComponents $publishableComponents,
        private LiveChanges $liveChanges,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): CallToolResult
    {
        return $this->runner->run($data, $context, $this->call(...));
    }

    public function call(object $tool): ToolResponse
    {
        if (!$tool instanceof PublishComponent && !$tool instanceof SetRouteLiveAt && !$tool instanceof SetRouteLiveUntil && !$tool instanceof MoveComponent && !$tool instanceof ReorderComponentGroup) {
            throw new \LogicException(\sprintf('%s is not a live changes tool.', $tool::class));
        }
        $this->liveChanges->assertAllowed();

        return match (true) {
            $tool instanceof PublishComponent => $this->publishComponent($tool),
            $tool instanceof SetRouteLiveAt => $this->setRouteDate($tool->iri, 'liveAt', $tool->liveAt),
            $tool instanceof SetRouteLiveUntil => $this->setRouteDate($tool->iri, 'liveUntil', $tool->liveUntil),
            $tool instanceof MoveComponent => $this->moveComponent($tool),
            $tool instanceof ReorderComponentGroup => $this->reorderComponentGroup($tool),
        };
    }

    private function publishComponent(PublishComponent $tool): ToolResponse
    {
        $component = $this->iriResolver->resource($tool->iri, AbstractComponent::class);
        $draft = $this->publishableComponents->draftToPublish($component) ?? throw new ToolRefusedException('This component has no draft to publish.', 409, $tool->iri);

        return $this->contentApi->patch($this->iriResolver->iri($draft), [$this->publishableComponents->publicationField($draft::class) => $tool->at ?? PublishableNormalizer::PUBLISH_NOW]);
    }

    private function setRouteDate(string $iri, string $field, ?string $date): ToolResponse
    {
        $this->iriResolver->assertItem($iri, Route::class);

        return $this->contentApi->patch($iri, [$field => self::NOW === $date ? new \DateTimeImmutable()->format(\DATE_ATOM) : $date]);
    }

    private function moveComponent(MoveComponent $tool): ToolResponse
    {
        $this->iriResolver->assertItem($tool->iri, AbstractComponent::class);

        return $this->contentApi->post($tool->iri . '/move', ['from' => $tool->from, 'to' => $tool->to]);
    }

    private function reorderComponentGroup(ReorderComponentGroup $tool): ToolResponse
    {
        $this->iriResolver->assertItem($tool->group, ComponentGroup::class);

        return $this->contentApi->patch($tool->group . '/order', ['componentPositions' => $tool->componentPositions]);
    }
}
