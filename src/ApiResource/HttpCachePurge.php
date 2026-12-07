<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\ApiResource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Post;
use ApiPlatform\OpenApi\Model\MediaType;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\RequestBody;
use Silverback\ApiComponentsBundle\DataProcessor\StateProcessor\HttpCachePurgeStateProcessor;

#[ApiResource]
#[Post(
    uriTemplate: '/http_cache/purge',
    status: 204,
    read: true,
    openapi: new Operation(requestBody: new RequestBody(
        description: 'The paths and cache tags to purge; with no body at all the whole HTTP cache is flushed',
        content: new \ArrayObject([
            'application/json' => new MediaType(new \ArrayObject([
                'type' => 'object',
                'properties' => [
                    'paths' => ['type' => 'array', 'minItems' => 1, 'items' => ['type' => 'string', 'pattern' => '^/']],
                    'tags' => ['type' => 'array', 'minItems' => 1, 'items' => ['type' => 'string', 'pattern' => '^[^\s,]+$']],
                ],
                'minProperties' => 1,
                'additionalProperties' => false,
            ])),
        ]),
        required: false,
    )),
    input: false,
    output: false,
    security: "is_granted('ROLE_CMS_ADMIN')",
    processor: HttpCachePurgeStateProcessor::class,
)]
class HttpCachePurge
{
}
