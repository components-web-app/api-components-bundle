<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Mcp\ApiResource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\McpTool;
use Cwa\ApiBundle\Mcp\State\ContentToolsProcessor;
use Cwa\ApiBundle\Mcp\ToolGate;

#[ApiResource(
    operations: [],
    openapi: false,
    hideHydraOperation: true,
    mcp: [
        self::TOOL => new McpTool(
            name: self::TOOL,
            title: 'Add a component',
            description: 'Create a component at the end of a component group, or in an empty component property of page data such as an article. Send either group, or pageData and property. A component that can be published is created as a draft. Any other component is refused where visitors could see it.',
            structuredContent: false,
            annotations: ['readOnlyHint' => false, 'destructiveHint' => false, 'openWorldHint' => false],
            security: ToolGate::SECURITY,
            processor: ContentToolsProcessor::class,
        ),
    ],
)]
final class AddComponent
{
    public const string TOOL = 'add_component';

    #[ApiProperty(description: 'The @id of the component group.')]
    public ?string $group = null;

    #[ApiProperty(description: 'The @id of the page data, such as an article, instead of a group.')]
    public ?string $pageData = null;

    #[ApiProperty(description: 'The component property of the page data to fill. It must be empty.')]
    public ?string $property = null;

    #[ApiProperty(description: 'The @type of the component, as get_resource returns it.', required: true)]
    public string $type = '';

    /**
     * @var array<string, mixed>
     */
    #[ApiProperty(description: 'The fields of the component by name, uiComponent and uiClassNames included. A relation to one resource is its @id.')]
    public array $fields = [];

    /**
     * @var array<string, array<string, string>>
     */
    #[ApiProperty(description: 'Copies a file the site already has into an upload field of this component, by upload field: {"file": {"from": "<@id of a component>", "field": "<its upload field>"}}. Leave out field when both have the same name. The copy is a new file, so changing or deleting either component leaves the other. An upload field cannot be set in fields, and a web address or file data is refused.')]
    public array $copyFiles = [];
}
