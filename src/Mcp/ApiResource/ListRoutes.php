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
            title: 'List routes',
            description: 'List the URLs of the site, live and draft, with the page or page data each one shows.',
            structuredContent: false,
            annotations: ['readOnlyHint' => true, 'openWorldHint' => false],
            security: AdminRoles::CMS_ADMIN_SECURITY,
            processor: ToolStateProcessor::class,
        ),
    ],
)]
final class ListRoutes
{
    public const string TOOL = 'list_routes';

    #[ApiProperty(description: 'Only routes whose path or name contains this text.')]
    public ?string $search = null;

    #[ApiProperty(description: 'The page of results, starting at 1.')]
    public int $page = 1;
}
