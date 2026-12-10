<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity;

use ApiPlatform\Metadata\ApiResource;
use Doctrine\ORM\Mapping as ORM;
use Silverback\ApiComponentsBundle\Entity\Utility\IdTrait;
use Silverback\ApiComponentsBundle\Mercure\MercureAuthorization;

#[ApiResource(mercure: true, security: "is_granted('ROLE_ADMIN') and object.owner == user", extraProperties: [MercureAuthorization::LIVE_TOPIC_SECURITY_EXTRA_PROPERTY => "is_granted('ROLE_USER')"])]
#[ORM\Entity]
class DummyObjectSecuredMercureResource
{
    use IdTrait;

    #[ORM\Column(nullable: true)]
    public ?string $owner = null;
}
