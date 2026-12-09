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
use Silverback\ApiComponentsBundle\Mcp\State\ToolStateProcessor;
use Silverback\ApiComponentsBundle\Mcp\ToolGate;

#[ApiResource(
    operations: [],
    openapi: false,
    hideHydraOperation: true,
    mcp: [
        self::TOOL => new McpTool(
            name: self::TOOL,
            title: 'Undo a change',
            description: 'Undo one change from the change history. A change to a component with drafts is undone in a new draft, which is never published. Anything else is undone at once, which needs the permission to make live changes when visitors can see it. Refused when the content has changed since, with the current state.',
            structuredContent: false,
            annotations: ['readOnlyHint' => false, 'destructiveHint' => false, 'openWorldHint' => false],
            security: ToolGate::SECURITY,
            processor: ToolStateProcessor::class,
        ),
    ],
)]
final class UndoChange
{
    public const string TOOL = 'undo_change';

    #[ApiProperty(description: 'The id of the change, from list_changes.', required: true)]
    public string $id = '';
}
