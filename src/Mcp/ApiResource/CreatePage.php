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
            title: 'Create a hidden page',
            description: 'Create a page with a draft URL. Visitors cannot see it until an admin makes its route live. It starts with no component groups.',
            structuredContent: false,
            annotations: ['readOnlyHint' => false, 'destructiveHint' => false, 'openWorldHint' => false],
            security: AdminRoles::CMS_ADMIN_SECURITY,
            processor: ToolStateProcessor::class,
        ),
    ],
)]
final class CreatePage
{
    public const string TOOL = 'create_page';

    #[ApiProperty(description: 'A unique internal name for the page.', required: true)]
    public string $reference = '';

    #[ApiProperty(description: 'The title of the page.', required: true)]
    public string $title = '';

    #[ApiProperty(description: 'The URL path, such as /shops/cardiff. With a parent it must start with the path of the parent.', required: true)]
    public string $path = '';

    #[ApiProperty(description: 'The @id of the layout. To copy a page, use its layout.', required: true)]
    public string $layout = '';

    #[ApiProperty(description: 'The front-end component that renders the page. To copy a page, use its uiComponent.', required: true)]
    public string $uiComponent = '';

    /**
     * @var list<string>|null
     */
    #[ApiProperty(description: 'The style class names of the page.')]
    public ?array $uiClassNames = null;

    #[ApiProperty(description: 'The meta description of the page.')]
    public ?string $metaDescription = null;

    #[ApiProperty(description: 'The @id of the parent page or page data, if the page is nested.')]
    public ?string $parent = null;
}
