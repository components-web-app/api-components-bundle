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
            title: 'Create a hidden article, product or other entry',
            description: 'Create a new entry of a type the site has, such as a blog article, news, an event or a product, with a draft URL. Use this rather than create_page whenever list_page_data_types has a type that fits, and call that first. Visitors cannot see the entry anywhere until an admin makes its route live, and then it is listed with the others. Its text and pictures are usually component properties: they start empty, and the answer names each with the types it accepts. Fill each with add_component, pageData and property. Components are drafts, which an admin publishes as well as making the route live.',
            structuredContent: false,
            annotations: ['readOnlyHint' => false, 'destructiveHint' => false, 'openWorldHint' => false],
            security: ToolGate::SECURITY,
            processor: ContentToolsProcessor::class,
        ),
    ],
)]
final class CreatePageData
{
    public const string TOOL = 'create_page_data';

    #[ApiProperty(description: 'The type of the entry, as list_page_data_types names it.', required: true)]
    public string $type = '';

    #[ApiProperty(description: 'The title of the entry.', required: true)]
    public string $title = '';

    #[ApiProperty(description: 'The URL path, such as /blog/cheese-hampers. It must start with the path of the parent, if there is one, then with the routePrefix of the type, if it has one.', required: true)]
    public string $path = '';

    #[ApiProperty(description: 'The @id of the template page. Leave it out when list_page_data_types gives the type one template.')]
    public ?string $template = null;

    #[ApiProperty(description: 'The meta description, which search engines show.')]
    public ?string $metaDescription = null;

    #[ApiProperty(description: 'The @id of the parent page or page data, if the entry is nested.')]
    public ?string $parent = null;

    /**
     * @var array<string, mixed>
     */
    #[ApiProperty(description: 'The fields of the type by name, as list_page_data_types lists them. A relation to one resource is its @id. Component properties are not fields.')]
    public array $fields = [];
}
