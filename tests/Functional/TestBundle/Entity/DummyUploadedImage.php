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
use Silverback\ApiComponentsBundle\Annotation as Silverback;
use Silverback\ApiComponentsBundle\Entity\Utility\IdTrait;
use Silverback\ApiComponentsBundle\Entity\Utility\UploadableTrait;
use Silverback\ApiComponentsBundle\Validator\Constraints\UploadedFile;
use Silverback\ApiComponentsBundle\Validator\Constraints\UploadedImage;
use Symfony\Component\HttpFoundation\File\File;

#[Silverback\Uploadable]
#[ApiResource]
#[ORM\Entity]
class DummyUploadedImage
{
    use IdTrait;
    use UploadableTrait;

    #[Silverback\UploadableField(adapter: 'local')]
    #[UploadedImage(mimeTypes: ['image/png', 'image/svg+xml'])]
    public ?File $file = null;

    public ?string $largeImageFilename = null;

    #[Silverback\UploadableField(adapter: 'local', property: 'largeImageFilename')]
    #[UploadedImage(maxSize: '10k')]
    public ?File $largeImage = null;

    public ?string $documentFilename = null;

    #[Silverback\UploadableField(adapter: 'local', property: 'documentFilename')]
    #[UploadedFile(profile: 'document')]
    public ?File $document = null;

    public ?string $largeDocumentFilename = null;

    #[Silverback\UploadableField(adapter: 'local', property: 'largeDocumentFilename')]
    #[UploadedFile(profile: 'document', maxSize: '1k', mimeTypes: ['application/pdf'])]
    public ?File $largeDocument = null;
}
