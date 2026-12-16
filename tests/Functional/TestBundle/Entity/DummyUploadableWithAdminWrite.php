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
use ApiPlatform\Metadata\Patch;
use Cwa\ApiBundle\Annotation as Cwa;
use Cwa\ApiBundle\Entity\Utility\IdTrait;
use Cwa\ApiBundle\Entity\Utility\UploadableTrait;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\HttpFoundation\File\File;

#[Cwa\Uploadable]
#[ApiResource(operations: [
    new Get(),
    new Patch(security: "is_granted('ROLE_ADMIN')", securityMessage: 'Only an admin may write this resource.'),
])]
#[ORM\Entity]
class DummyUploadableWithAdminWrite
{
    use IdTrait;
    use UploadableTrait;

    #[Cwa\UploadableField(adapter: 'local')]
    public ?File $file = null;
}
