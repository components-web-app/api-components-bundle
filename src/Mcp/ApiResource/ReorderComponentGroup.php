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
            title: 'Reorder a component group',
            description: 'Put the component positions of a group in a new order. Positions left out keep their place after the one before them. Needs the permission to make live changes, which an admin gives this assistant in the CMS.',
            structuredContent: false,
            annotations: ['readOnlyHint' => false, 'destructiveHint' => false, 'openWorldHint' => false],
            security: ToolGate::SECURITY,
            processor: ToolStateProcessor::class,
        ),
    ],
)]
final class ReorderComponentGroup
{
    public const string TOOL = 'reorder_component_group';

    #[ApiProperty(description: 'The @id of the component group.', required: true)]
    public string $group = '';

    /**
     * @var list<string>
     */
    #[ApiProperty(description: 'The @id of each component position, in the new order.', required: true)]
    public array $componentPositions = [];
}
