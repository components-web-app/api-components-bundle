<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Functional\TestBundle\Entity;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use Cwa\ApiBundle\Tests\Functional\TestBundle\StateProvider\UnpersistedComponentStateProvider;
use Ramsey\Uuid\Uuid;

/**
 * @author Daniel West <daniel@silverback.is>
 */
#[ApiResource(provider: UnpersistedComponentStateProvider::class)]
class DummyUnpersistedComponent
{
    #[ApiProperty(identifier: true)]
    private string $id;

    public function __construct()
    {
        $this->id = Uuid::uuid4()->getHex()->toString();
    }

    #[ApiProperty(readable: false)]
    public function getId(): string
    {
        return $this->id;
    }
}
