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
use Ramsey\Uuid\Uuid;
use Silverback\ApiComponentsBundle\Mcp\ApiResource\ListChanges;
use Silverback\ApiComponentsBundle\Mcp\ApiResource\RestoreVersion;
use Silverback\ApiComponentsBundle\Mcp\ContentApi;
use Silverback\ApiComponentsBundle\Mcp\ToolRefusedException;
use Silverback\ApiComponentsBundle\Mcp\ToolResponse;
use Silverback\ApiComponentsBundle\Mcp\ToolRunner;
use Symfony\Component\HttpFoundation\Response;

/**
 * @implements ProcessorInterface<object, CallToolResult>
 */
final readonly class HistoryToolsProcessor implements ProcessorInterface
{
    private const string CHANGES = '/_/change_history_entries';

    public function __construct(
        private ToolRunner $runner,
        private ContentApi $contentApi,
        private bool $changeHistoryEnabled,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): CallToolResult
    {
        return $this->runner->run($data, $context, $this->call(...));
    }

    public function call(object $tool): ToolResponse
    {
        if (!$tool instanceof ListChanges && !$tool instanceof RestoreVersion) {
            throw new \LogicException(\sprintf('%s is not a change history tool.', $tool::class));
        }
        if (!$this->changeHistoryEnabled) {
            throw new ToolRefusedException('The change history is not turned on for this site.', Response::HTTP_NOT_FOUND);
        }
        if ($tool instanceof ListChanges) {
            return $this->contentApi->get(self::CHANGES, array_filter(['resource' => $tool->resource, 'mine' => $tool->mine ? 'true' : null, 'kind' => $tool->kind, 'page' => $tool->page], static fn (string|int|null $value): bool => null !== $value));
        }
        if (!Uuid::isValid($tool->id)) {
            throw new ToolRefusedException('There is no such change.', Response::HTTP_NOT_FOUND);
        }

        return $this->contentApi->post(self::CHANGES . '/' . $tool->id . '/restore', []);
    }
}
