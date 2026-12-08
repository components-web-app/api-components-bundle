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
            title: 'Update a component',
            description: 'Change fields of a component. A published component keeps its live content and the change is saved to its draft. A component that cannot have a draft is refused where visitors could see it, and so is one scheduled to be published.',
            structuredContent: false,
            annotations: ['readOnlyHint' => false, 'destructiveHint' => false, 'openWorldHint' => false],
            security: AdminRoles::CMS_ADMIN_SECURITY,
            processor: ToolStateProcessor::class,
        ),
    ],
)]
final class UpdateComponent
{
    public const string TOOL = 'update_component';

    #[ApiProperty(description: 'The @id of the component.', required: true)]
    public string $iri = '';

    /**
     * @var array<string, mixed>
     */
    #[ApiProperty(description: 'The fields to change by name. A relation to one resource is its @id.', required: true)]
    public array $fields = [];
}
