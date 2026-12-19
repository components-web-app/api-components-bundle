<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Functional\TestBundle\Entity;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Post;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Model\DummyOutput;
use Cwa\ApiBundle\Tests\Functional\TestBundle\StateProvider\DummyOutputStateProvider;

#[ApiResource(operations: [
    new Get(output: DummyOutput::class, provider: DummyOutputStateProvider::class),
    new Post(uriTemplate: '/dummy_resource_with_outputs/{id}/start', status: 200, input: false, output: DummyOutput::class, provider: DummyOutputStateProvider::class, processor: DummyOutputStateProvider::class),
])]
class DummyResourceWithOutput
{
    #[ApiProperty(identifier: true)]
    public string $id = '';
}
