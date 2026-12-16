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
use Cwa\ApiBundle\Entity\Utility\UploadableTrait;
use Cwa\ApiBundle\Validator\Constraints\UploadedFile;
use Cwa\ApiBundle\Validator\Constraints\UploadedImage;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\HttpFoundation\File\File;

#[Cwa\Uploadable]
#[ApiResource]
#[ORM\Entity]
class DummyUploadedImage
{
    use IdTrait;
    use UploadableTrait;

    #[Cwa\UploadableField(adapter: 'local')]
    #[UploadedImage(mimeTypes: ['image/png', 'image/svg+xml'])]
    public ?File $file = null;

    public ?string $largeImageFilename = null;

    #[Cwa\UploadableField(adapter: 'local', property: 'largeImageFilename')]
    #[UploadedImage(maxSize: '10k')]
    public ?File $largeImage = null;

    public ?string $documentFilename = null;

    #[Cwa\UploadableField(adapter: 'local', property: 'documentFilename')]
    #[UploadedFile(profile: 'document')]
    public ?File $document = null;

    public ?string $largeDocumentFilename = null;

    #[Cwa\UploadableField(adapter: 'local', property: 'largeDocumentFilename')]
    #[UploadedFile(profile: 'document', maxSize: '1k', mimeTypes: ['application/pdf'])]
    public ?File $largeDocument = null;
}
