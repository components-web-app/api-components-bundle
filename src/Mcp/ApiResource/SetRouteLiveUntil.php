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
            title: 'Take a URL offline',
            description: 'Set when a route stops being live: now to take it offline, a date to schedule that, or null so it never ends. Everything below the route goes offline with it. Needs the permission to make live changes, which an admin gives this assistant in the CMS.',
            structuredContent: false,
            annotations: ['readOnlyHint' => false, 'destructiveHint' => false, 'openWorldHint' => false],
            security: ToolGate::SECURITY,
            processor: ToolStateProcessor::class,
        ),
    ],
)]
final class SetRouteLiveUntil
{
    public const string TOOL = 'set_route_live_until';

    #[ApiProperty(description: 'The @id of the route.', required: true)]
    public string $iri = '';

    #[ApiProperty(description: 'now, an ISO 8601 date and time, or null.', required: true)]
    public ?string $liveUntil = null;
}
