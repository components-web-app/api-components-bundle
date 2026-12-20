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
            title: 'Update a component',
            description: 'Change fields of a component. A published component keeps its live content and the change is saved to its draft. A component that cannot have a draft is refused where visitors could see it, and so is one scheduled to be published.',
            structuredContent: false,
            annotations: ['readOnlyHint' => false, 'destructiveHint' => false, 'openWorldHint' => false],
            security: ToolGate::SECURITY,
            processor: ContentToolsProcessor::class,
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
    #[ApiProperty(description: 'The fields to change by name. A relation to one resource is its @id.')]
    public array $fields = [];

    /**
     * @var array<string, array<string, string>>
     */
    #[ApiProperty(description: 'Copies a file the site already has into an upload field of this component, by upload field: {"file": {"from": "<@id of a component>", "field": "<its upload field>"}}. Leave out field when both have the same name. The copy is a new file, so changing or deleting either component leaves the other. An upload field cannot be set in fields, and a web address or file data is refused.')]
    public array $copyFiles = [];
}
