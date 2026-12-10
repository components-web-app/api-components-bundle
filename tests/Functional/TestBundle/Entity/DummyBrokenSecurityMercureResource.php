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

#[ApiResource(mercure: true, security: "is_granted('ROLE_ADMIN') or user.undefinedMethod()", extraProperties: [MercureAuthorization::LIVE_TOPIC_SECURITY_EXTRA_PROPERTY => "is_granted('ROLE_USER')"])]
#[ORM\Entity]
class DummyBrokenSecurityMercureResource
{
    use IdTrait;
}
