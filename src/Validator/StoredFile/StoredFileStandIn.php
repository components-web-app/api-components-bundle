<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Validator\StoredFile;

use Silverback\ApiComponentsBundle\Helper\OrphanedFile\StoredFile;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class StoredFileStandIn extends UploadedFile
{
    private const int PNG_HEADER_MINIMUM_SIZE = 25;

    /**
     * @param resource $handle
     */
    private function __construct(
        private readonly mixed $handle,
        string $originalName,
        private readonly string $storedMimeType,
    ) {
        parent::__construct(stream_get_meta_data($handle)['uri'], $originalName, $storedMimeType, null, true);
    }

    public static function sized(StoredFile $file): self
    {
        $handle = self::handle();
        ftruncate($handle, $file->getSize());

        return new self($handle, $file->getFilename(), $file->getMimeType());
    }

    public static function measurable(StoredFile $file): self
    {
        $handle = self::handle();
        $size = $file->getSize();
        $dimensions = $file->isSvg() ? null : $file->getCachedDimensions();
        if (\is_array($dimensions) && $size >= self::PNG_HEADER_MINIMUM_SIZE) {
            fwrite($handle, "\x89PNG\r\n\x1a\n" . pack('N', 13) . 'IHDR' . pack('NN', ...$dimensions));
            ftruncate($handle, $size);
        } elseif (false === $dimensions) {
            ftruncate($handle, $size);
        } else {
            $source = $file->readStream();
            try {
                stream_copy_to_stream($source, $handle);
            } finally {
                fclose($source);
            }
        }

        return new self($handle, $file->getFilename(), $file->getMimeType());
    }

    public function getMimeType(): string
    {
        return $this->storedMimeType;
    }

    /**
     * @return resource
     */
    private static function handle()
    {
        $handle = tmpfile();
        if (false === $handle) {
            throw new \RuntimeException('A temporary file could not be created to check a stored file.');
        }

        return $handle;
    }
}
