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

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\McpTool;
use Cwa\ApiBundle\Mcp\State\ReadToolsProcessor;
use Cwa\ApiBundle\Mcp\ToolGate;

#[ApiResource(
    operations: [],
    openapi: false,
    hideHydraOperation: true,
    mcp: [
        self::TOOL => new McpTool(
            name: self::TOOL,
            title: 'List the types of article, product and other entry',
            description: 'List the types of page data the site has, such as a blog article or a product, for create_page_data. Each type has its routePrefix, templates, fields, component properties with the component types each accepts, and the @id of a recent entry to read as an example. componentTypes gives the fields and upload fields of those component types; add_component refuses one with no drafts in a page data property.',
            structuredContent: false,
            annotations: ['readOnlyHint' => true, 'openWorldHint' => false],
            security: ToolGate::SECURITY,
            processor: ReadToolsProcessor::class,
        ),
    ],
)]
final class ListPageDataTypes
{
    public const string TOOL = 'list_page_data_types';
}
