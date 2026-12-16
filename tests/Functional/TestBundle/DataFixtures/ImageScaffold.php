<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Functional\TestBundle\DataFixtures;

use Cwa\ApiBundle\Fixture\AbstractCwaScaffold;
use Cwa\ApiBundle\Fixture\CwaFixtureBuilder;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyMercureUploadableWithImagineFilters;
use Doctrine\Bundle\FixturesBundle\FixtureGroupInterface;
use Symfony\Component\HttpFoundation\File\File;

class ImageScaffold extends AbstractCwaScaffold implements FixtureGroupInterface
{
    public static function getGroups(): array
    {
        return ['cwa_image'];
    }

    public function build(CwaFixtureBuilder $cwa): void
    {
        $image = new DummyMercureUploadableWithImagineFilters();
        $image->file = new File(__DIR__ . '/../../assets/files/image.png');
        $cwa->persist($image);
    }
}
