<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\ChangeHistory\ApiResource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use Silverback\ApiComponentsBundle\Action\ChangeHistory\ChangeHistoryRouteLoader;
use Silverback\ApiComponentsBundle\DataProvider\StateProvider\ChangeHistoryStateProvider;

#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/change_history_entries',
            name: ChangeHistoryRouteLoader::LIST,
        ),
        new Get(
            uriTemplate: '/change_history_entries/{id}',
            requirements: ChangeHistoryRouteLoader::UUID,
            name: ChangeHistoryRouteLoader::ENTRY,
        ),
    ],
    formats: ['jsonld' => ['application/ld+json'], 'json' => ['application/json']],
    openapi: false,
    paginationEnabled: false,
    provider: ChangeHistoryStateProvider::class,
)]
final class ChangeHistory
{
    #[ApiProperty(identifier: true)]
    public string $id = '';
}
