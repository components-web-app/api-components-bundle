<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Factory\Uploadable;

use League\Flysystem\Filesystem;

interface UploadableUrlGeneratorInterface
{
    public const TAG = 'cwa_api.uploadable.url_generator';

    public function generateUrl(object $object, string $fileProperty, Filesystem $filesystem, string $path): string;
}
