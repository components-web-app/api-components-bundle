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
            title: 'Move a component',
            description: 'Move a component from a component position or a page data property to a component group or another page data property. A move that would delete a position is refused. Needs the permission to make live changes, which an admin gives this assistant in the CMS.',
            structuredContent: false,
            annotations: ['readOnlyHint' => false, 'destructiveHint' => false, 'openWorldHint' => false],
            security: ToolGate::SECURITY,
            processor: ToolStateProcessor::class,
        ),
    ],
)]
final class MoveComponent
{
    public const string TOOL = 'move_component';

    #[ApiProperty(description: 'The @id of the component.', required: true)]
    public string $iri = '';

    /**
     * @var array<string, mixed>
     */
    #[ApiProperty(description: 'Where it is: {componentPosition} or {pageData, property}.', required: true)]
    public array $from = [];

    /**
     * @var array<string, mixed>
     */
    #[ApiProperty(description: 'Where it goes: {componentGroup, after?, before?} or {pageData, property}.', required: true)]
    public array $to = [];
}
