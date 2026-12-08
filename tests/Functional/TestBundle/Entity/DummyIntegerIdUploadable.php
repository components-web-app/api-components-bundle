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

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use Doctrine\ORM\Mapping as ORM;
use Silverback\ApiComponentsBundle\Annotation as Silverback;
use Silverback\ApiComponentsBundle\Entity\Utility\UploadableTrait;
use Symfony\Component\HttpFoundation\File\File;

#[Silverback\Uploadable]
#[ApiResource(operations: [new Get()])]
#[ORM\Entity]
class DummyIntegerIdUploadable
{
    use UploadableTrait;

    #[Silverback\UploadableField(adapter: 'local')]
    public ?File $file = null;

    public function __construct(
        #[ORM\Id]
        #[ORM\Column]
        public int $id,
        #[ApiProperty(readableLink: true)]
        #[ORM\ManyToOne(targetEntity: DummyIntegerIdUploadableChild::class, cascade: ['persist'])]
        public ?DummyIntegerIdUploadableChild $child = null,
    ) {
    }
}
