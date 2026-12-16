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

use ApiPlatform\Metadata\ApiResource;
use Cwa\ApiBundle\Annotation as Cwa;
use Cwa\ApiBundle\Entity\Utility\IdTrait;
use Cwa\ApiBundle\Entity\Utility\TimestampedTrait;
use Doctrine\ORM\Mapping as ORM;

/**
 * @author Daniel West <daniel@silverback.is>
 */
#[Cwa\Timestamped]
#[ApiResource(mercure: true)]
#[ORM\Entity]
class DummyTimestamped
{
    use IdTrait;
    use TimestampedTrait;
}
