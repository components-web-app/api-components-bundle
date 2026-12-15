<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Utility;

use League\Flysystem\FilesystemOperator;

final class StoredImageSize
{
    /**
     * @return array{int, int}|null
     */
    public static function read(FilesystemOperator $filesystem, string $path): ?array
    {
        $source = $filesystem->readStream($path);
        $copy = tmpfile();
        try {
            if (false === $copy) {
                throw new \RuntimeException('A temporary file could not be created to read an image size.');
            }
            stream_copy_to_stream($source, $copy);
            $size = @getimagesize(stream_get_meta_data($copy)['uri']);
        } finally {
            fclose($source);
            if (false !== $copy) {
                fclose($copy);
            }
        }

        return $size ? [$size[0], $size[1]] : null;
    }
}
