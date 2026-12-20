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
            title: 'Update the title, description or fields of a page or entry',
            description: 'Change the title or meta description of a page, or of page data such as an article or a product, or the fields of page data. Pages have no drafts, so one that visitors can see, now or on a scheduled date, is refused unless this connection may change live content. Change text and pictures with update_component.',
            structuredContent: false,
            annotations: ['readOnlyHint' => false, 'destructiveHint' => false, 'openWorldHint' => false],
            security: ToolGate::SECURITY,
            processor: ContentToolsProcessor::class,
        ),
    ],
)]
final class UpdatePage
{
    public const string TOOL = 'update_page';

    #[ApiProperty(description: 'The @id of the page or page data.', required: true)]
    public string $iri = '';

    #[ApiProperty(description: 'The new title. Leave it out to keep the current one. The URL path does not change with it.')]
    public ?string $title = null;

    #[ApiProperty(description: 'The new meta description, which search engines show. Leave it out to keep the current one.')]
    public ?string $metaDescription = null;

    /**
     * @var array<string, mixed>
     */
    #[ApiProperty(description: 'The fields of page data to change by name, as list_page_data_types lists them. A page has none.')]
    public array $fields = [];
}
