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
use Cwa\ApiBundle\Entity\Utility\UploadableTrait;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\Validator\Constraints as Assert;

#[Cwa\Uploadable]
#[ApiResource]
#[ORM\Entity]
class DummyImageComponent extends AbstractComponent
{
    use UploadableTrait;

    #[ORM\Column(nullable: true)]
    #[Assert\Length(max: 255)]
    public ?string $caption = null;

    #[Cwa\UploadableField(adapter: 'local', prefix: 'images/', imagineFilters: ['thumbnail', 'square_thumbnail'])]
    public ?File $file = null;
}
