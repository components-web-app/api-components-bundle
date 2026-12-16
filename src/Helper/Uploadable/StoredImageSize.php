<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Helper\Uploadable;

use League\Flysystem\FilesystemOperator;

final class StoredImageSize
{
    /**
     * @return array{int, int}|null
     */
    public static function read(FilesystemOperator $filesystem, string $path): ?array
    {
        return self::fromLocalCopy($filesystem, $path, self::rasterSize(...));
    }

    /**
     * @template T
     *
     * @param callable(string): T $read
     *
     * @return T
     */
    public static function fromLocalCopy(FilesystemOperator $filesystem, string $path, callable $read): mixed
    {
        $source = $filesystem->readStream($path);
        $copy = tmpfile();
        try {
            if (false === $copy) {
                throw new \RuntimeException('A temporary file could not be created to read a stored file.');
            }
            stream_copy_to_stream($source, $copy);

            return $read(stream_get_meta_data($copy)['uri']);
        } finally {
            fclose($source);
            if (false !== $copy) {
                fclose($copy);
            }
        }
    }

    /**
     * @return array{int, int}|null
     */
    public static function rasterSize(string $localPath): ?array
    {
        $size = @getimagesize($localPath);
        if (false === $size || 0 === $size[0] || 0 === $size[1]) {
            return null;
        }

        return [$size[0], $size[1]];
    }
}
