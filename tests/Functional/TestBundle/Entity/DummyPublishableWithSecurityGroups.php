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
use Cwa\ApiBundle\Entity\Core\AbstractComponent;
use Cwa\ApiBundle\Entity\Utility\PublishableTrait;
use Doctrine\ORM\Mapping as ORM;

/**
 * @author Daniel West <daniel@silverback.is>
 */
#[Cwa\Publishable(isGranted: "is_granted('ROLE_USER')")]
#[ApiResource]
#[ORM\Entity]
class DummyPublishableWithSecurityGroups extends AbstractComponent
{
    use PublishableTrait;

    /**
     * @var string a reference for this component
     */
    #[ORM\Column]
    public string $reference = '';
}
