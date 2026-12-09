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
            title: 'Publish a component',
            description: 'Publish the draft of a component now, or schedule it with at. Needs the permission to make live changes, which an admin gives this assistant in the CMS.',
            structuredContent: false,
            annotations: ['readOnlyHint' => false, 'destructiveHint' => false, 'openWorldHint' => false],
            security: ToolGate::SECURITY,
            processor: ToolStateProcessor::class,
        ),
    ],
)]
final class PublishComponent
{
    public const string TOOL = 'publish_component';

    #[ApiProperty(description: 'The @id of the component or of its draft.', required: true)]
    public string $iri = '';

    #[ApiProperty(description: 'When to publish, as an ISO 8601 date and time. Leave out to publish now.')]
    public ?string $at = null;
}
