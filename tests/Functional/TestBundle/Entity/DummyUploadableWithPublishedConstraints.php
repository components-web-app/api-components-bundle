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
use Cwa\ApiBundle\Entity\Utility\UploadableTrait;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\Validator\Constraints as Assert;

#[Cwa\Publishable(validationGroups: ['publish_files', 'publish_images'])]
#[Cwa\Uploadable]
#[ApiResource]
#[ORM\Entity]
class DummyUploadableWithPublishedConstraints extends AbstractComponent
{
    use PublishableTrait;
    use UploadableTrait;

    #[Cwa\UploadableField(adapter: 'local')]
    #[Assert\File(mimeTypes: ['image/png'])]
    #[Assert\File(maxSize: '1M', groups: ['publish_files'])]
    #[Assert\Image(maxPixels: 300_000, groups: ['publish_images'])]
    public ?File $file = null;
}
