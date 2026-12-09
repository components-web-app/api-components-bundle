<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Realtime\ApiResource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Post;
use ApiPlatform\OpenApi\Model\MediaType;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\RequestBody;
use Silverback\ApiComponentsBundle\ApiPlatform\Metadata\Resource\ContentWriteSecurityResourceMetadataCollectionFactory;
use Silverback\ApiComponentsBundle\DataProcessor\StateProcessor\RealtimeEventStateProcessor;

#[ApiResource]
#[Post(
    uriTemplate: '/realtime',
    name: self::OPERATION_NAME,
    status: 202,
    read: true,
    openapi: new Operation(requestBody: new RequestBody(
        description: 'The event to publish, at most 16384 bytes',
        content: new \ArrayObject([
            'application/json' => new MediaType(new \ArrayObject([
                'type' => 'object',
                'properties' => [
                    'clientId' => ['type' => 'string', 'format' => 'uuid'],
                    'event' => ['type' => 'string', 'pattern' => '^[a-z][a-z0-9_.:-]{0,63}$'],
                    'iri' => ['type' => ['string', 'null']],
                    'data' => ['description' => 'Any JSON value, published as it is'],
                ],
                'required' => ['clientId', 'event'],
            ])),
        ]),
        required: true,
    )),
    input: false,
    output: false,
    security: self::SECURITY,
    extraProperties: [ContentWriteSecurityResourceMetadataCollectionFactory::DRAFT_PERMISSION_EXTRA_PROPERTY => true],
    processor: RealtimeEventStateProcessor::class,
)]
class RealtimeEvent
{
    public const string OPERATION_NAME = 'cwa_realtime_event';
    public const string SECURITY = "is_granted('ROLE_CMS_ADMIN')";
}
