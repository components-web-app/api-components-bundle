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

/**
 * Two independent uploadable fields, each requiring a file before the resource can be published:
 *  - $file: uses a custom requiredOnPublishMessage.
 *  - $preview: uses the default fallback message and its own storage property.
 *
 * @author Daniel West <daniel@silverback.is>
 */
#[Cwa\Publishable]
#[Cwa\Uploadable]
#[ApiResource]
#[ORM\Entity]
class DummyUploadableRequiredOnPublish extends AbstractComponent
{
    use PublishableTrait;
    use UploadableTrait;

    public ?string $previewFilename = null;

    #[Cwa\UploadableField(adapter: 'local', requiredOnPublish: true, requiredOnPublishMessage: 'You must upload a file before publishing.')]
    public ?File $file = null;

    #[Cwa\UploadableField(adapter: 'local', property: 'previewFilename', requiredOnPublish: true)]
    public ?File $preview = null;
}
