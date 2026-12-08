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
use Silverback\ApiComponentsBundle\Security\AdminRoles;

#[ApiResource(
    operations: [],
    openapi: false,
    hideHydraOperation: true,
    mcp: [
        self::TOOL => new McpTool(
            name: self::TOOL,
            title: 'Add a component',
            description: 'Create a component at the end of a component group. A component that can be published is created as a draft. Any other component is refused where visitors could see it.',
            structuredContent: false,
            annotations: ['readOnlyHint' => false, 'destructiveHint' => false, 'openWorldHint' => false],
            security: AdminRoles::CMS_ADMIN_SECURITY,
            processor: ToolStateProcessor::class,
        ),
    ],
)]
final class AddComponent
{
    public const string TOOL = 'add_component';

    #[ApiProperty(description: 'The @id of the component group.', required: true)]
    public string $group = '';

    #[ApiProperty(description: 'The @type of the component, as get_resource returns it.', required: true)]
    public string $type = '';

    /**
     * @var array<string, mixed>
     */
    #[ApiProperty(description: 'The fields of the component by name, uiComponent and uiClassNames included. A relation to one resource is its @id.')]
    public array $fields = [];
}
