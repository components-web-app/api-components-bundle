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

use Cwa\ApiBundle\Entity\Core\AbstractComponent;
use Doctrine\ORM\Mapping as ORM;

#[ORM\MappedSuperclass]
abstract class AbstractDummyAppComponent extends AbstractComponent
{
    #[ORM\Column(nullable: true)]
    public ?string $theme = null;
}
