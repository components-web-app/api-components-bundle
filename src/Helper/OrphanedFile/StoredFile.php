<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Helper\OrphanedFile;

use League\Flysystem\FilesystemOperator;

final class StoredFile
{
    public const string SVG_MIME_TYPE = 'image/svg+xml';

    private ?string $mimeType = null;
    private ?int $size = null;
    /** @var array{int, int}|false|null */
    private array|false|null $cachedDimensions = null;

    /**
     * @param array{mimeType: string, fileSize: int, width: ?int, height: ?int}|null $fileInfo
     */
    public function __construct(
        private readonly FilesystemOperator $filesystem,
        private readonly string $path,
        ?array $fileInfo = null,
    ) {
        if (null !== $fileInfo) {
            $this->mimeType = $fileInfo['mimeType'];
            $this->size = $fileInfo['fileSize'];
            $this->cachedDimensions = null !== $fileInfo['width'] && null !== $fileInfo['height'] ? [$fileInfo['width'], $fileInfo['height']] : false;
        }
    }

    public function getPath(): string
    {
        return $this->path;
    }

    public function getFilename(): string
    {
        return basename($this->path);
    }

    public function getMimeType(): string
    {
        return $this->mimeType ??= $this->filesystem->mimeType($this->path);
    }

    public function getSize(): int
    {
        return $this->size ??= $this->filesystem->fileSize($this->path);
    }

    public function isSvg(): bool
    {
        return self::SVG_MIME_TYPE === $this->getMimeType();
    }

    /**
     * @return array{int, int}|false|null the dimensions its file info row holds, false when the row holds none, null with no row
     */
    public function getCachedDimensions(): array|false|null
    {
        return $this->cachedDimensions;
    }

    /**
     * @return resource
     */
    public function readStream()
    {
        return $this->filesystem->readStream($this->path);
    }
}
