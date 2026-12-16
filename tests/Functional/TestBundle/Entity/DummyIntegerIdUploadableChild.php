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
use ApiPlatform\Metadata\Get;
use Cwa\ApiBundle\Annotation as Cwa;
use Cwa\ApiBundle\Entity\Utility\UploadableTrait;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\HttpFoundation\File\File;

#[Cwa\Uploadable]
#[ApiResource(operations: [new Get()])]
#[ORM\Entity]
class DummyIntegerIdUploadableChild
{
    use UploadableTrait;

    #[Cwa\UploadableField(adapter: 'local')]
    public ?File $file = null;

    public function __construct(
        #[ORM\Id]
        #[ORM\Column]
        public int $id,
    ) {
    }
}
