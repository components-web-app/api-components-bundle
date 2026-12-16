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
            title: 'Restore a version',
            description: 'Put a resource back to its version after one change in the change history, overwriting later edits. A component with drafts is restored into its draft, which is never published. Anything else is restored at once, which needs the permission to make live changes when visitors can see it. A restore is recorded as a new change, so restoring the change before it takes the restore back. Refused when the resource, or the group a move goes back to, no longer exists. Files are never restored, because earlier files are not kept: when the resource has upload fields, the result lists them under files, its current files are kept, and an earlier file comes back only when the admin uploads it again.',
            structuredContent: false,
            annotations: ['readOnlyHint' => false, 'destructiveHint' => false, 'openWorldHint' => false],
            security: ToolGate::SECURITY,
            processor: HistoryToolsProcessor::class,
        ),
    ],
)]
final class RestoreVersion
{
    public const string TOOL = 'restore_version';

    #[ApiProperty(description: 'The id of the change whose version to restore, from list_changes.', required: true)]
    public string $id = '';
}
