<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Helper\Uploadable;

use Cwa\ApiBundle\Annotation\UploadableField;
use Cwa\ApiBundle\Flysystem\FilesystemFactory;
use Cwa\ApiBundle\Utility\StoredFileWriteConfig;
use League\Flysystem\Filesystem;
use Symfony\Contracts\Service\ResetInterface;

final class UploadableCacheControl implements ResetInterface
{
    /**
     * @var array<string, ?string>
     */
    private array $variantSources = [];
    private readonly ?string $original;
    private readonly ?string $imagine;

    public function __construct(
        private readonly FilesystemFactory $filesystemFactory,
        ?string $original,
        ?string $imagine,
    ) {
        $this->original = '' === trim((string) $original) ? null : $original;
        $this->imagine = '' === trim((string) $imagine) ? null : $imagine;
    }

    public function forOriginal(UploadableField $field): ?string
    {
        return self::resolve($field->cacheControl, $this->original);
    }

    public function forImagine(UploadableField $field): ?string
    {
        return self::resolve($field->imagineCacheControl, $this->imagine);
    }

    public function registerVariantSource(string $path, UploadableField $field): void
    {
        $this->variantSources[$path] = $this->forImagine($field);
    }

    public function unregisterVariantSource(string $path): void
    {
        unset($this->variantSources[$path]);
    }

    public function forVariantOf(string $path): ?string
    {
        return \array_key_exists($path, $this->variantSources) ? $this->variantSources[$path] : $this->imagine;
    }

    public function writeConfig(Filesystem $filesystem, array $config, ?string $cacheControl, ?string $mimeType): array
    {
        $adapter = $this->filesystemFactory->getAdapterOf($filesystem);

        return StoredFileWriteConfig::withContentDisposition($adapter, StoredFileWriteConfig::withCacheControl($adapter, $config, $cacheControl), $mimeType);
    }

    public function reset(): void
    {
        $this->variantSources = [];
    }

    private static function resolve(string|false|null $override, ?string $default): ?string
    {
        if (false === $override) {
            return null;
        }

        return $override ?? $default;
    }
}
