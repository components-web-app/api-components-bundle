<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Mcp\ApiResource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\McpTool;
use Silverback\ApiComponentsBundle\Mcp\State\HistoryToolsProcessor;
use Silverback\ApiComponentsBundle\Mcp\ToolGate;

#[ApiResource(
    operations: [],
    openapi: false,
    hideHydraOperation: true,
    mcp: [
        self::TOOL => new McpTool(
            name: self::TOOL,
            title: 'List changes',
            description: 'List the change history of the site, newest first: who made each change, with which assistant, and the fields before and after. Filter by the @id of a resource, by changes the signed-in admin made (mine) or by kind (create, update, publish, schedule, move, reorder, delete).',
            structuredContent: false,
            annotations: ['readOnlyHint' => true, 'openWorldHint' => false],
            security: ToolGate::SECURITY,
            processor: HistoryToolsProcessor::class,
        ),
    ],
)]
final class ListChanges
{
    public const string TOOL = 'list_changes';

    #[ApiProperty(description: 'Only changes to the resource with this @id.')]
    public ?string $resource = null;

    #[ApiProperty(description: 'Only changes made by the signed-in admin, with or without an assistant.')]
    public bool $mine = false;

    #[ApiProperty(description: 'Only changes of this kind.')]
    public ?string $kind = null;

    #[ApiProperty(description: 'The page of results, starting at 1.')]
    public int $page = 1;
}
