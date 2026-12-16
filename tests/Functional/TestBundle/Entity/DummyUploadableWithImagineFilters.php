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
use Cwa\ApiBundle\Entity\Utility\ImagineFiltersInterface;
use Cwa\ApiBundle\Entity\Utility\UploadableTrait;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\HttpFoundation\Request;

/**
 * @author Daniel West <daniel@silverback.is>
 */
#[Cwa\Uploadable]
#[ApiResource]
#[ORM\Entity]
class DummyUploadableWithImagineFilters implements ImagineFiltersInterface
{
    use IdTrait;
    use UploadableTrait;

    #[Cwa\UploadableField(adapter: 'local')]
    public ?File $file = null;

    public function getImagineFilters(string $property, ?Request $request): array
    {
        return ['thumbnail', 'square_thumbnail', 'webp_thumbnail'];
    }
}
