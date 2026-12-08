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
            title: 'Create a component group',
            description: 'Create an empty component group in a hidden page, or in a component that is only on hidden pages. Refused where visitors could see it.',
            structuredContent: false,
            annotations: ['readOnlyHint' => false, 'destructiveHint' => false, 'openWorldHint' => false],
            security: AdminRoles::CMS_ADMIN_SECURITY,
            processor: ToolStateProcessor::class,
        ),
    ],
)]
final class CreateComponentGroup
{
    public const string TOOL = 'create_component_group';

    #[ApiProperty(description: 'The @id of the page or component the group belongs to.', required: true)]
    public string $owner = '';

    #[ApiProperty(description: 'The name the front end looks the group up by. It is the start of an existing group reference, before the underscore and the location: primary in primary_/_/pages/1234.', required: true)]
    public string $name = '';

    /**
     * @var list<string>|null
     */
    #[ApiProperty(description: 'The allowedComponents of the group being copied.')]
    public ?array $allowedComponents = null;

    /**
     * @var array<string, mixed>|null
     */
    #[ApiProperty(description: 'The allowedComponentUi of the group being copied.')]
    public ?array $allowedComponentUi = null;

    #[ApiProperty(description: 'The maxComponents of the group being copied.')]
    public ?int $maxComponents = null;
}
