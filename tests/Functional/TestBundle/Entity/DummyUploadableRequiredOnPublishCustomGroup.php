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

#[Cwa\Publishable(validationGroups: ['custom_publish_group'])]
#[Cwa\Uploadable]
#[ApiResource]
#[ORM\Entity]
class DummyUploadableRequiredOnPublishCustomGroup extends AbstractComponent
{
    use PublishableTrait;
    use UploadableTrait;

    #[Cwa\UploadableField(adapter: 'local', requiredOnPublish: true)]
    public ?File $file = null;
}
