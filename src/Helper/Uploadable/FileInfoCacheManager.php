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

use Silverback\ApiComponentsBundle\Entity\Core\FileInfo;
use Silverback\ApiComponentsBundle\Repository\Core\FileInfoRepository;

/**
 * @internal
 */
class FileInfoCacheManager
{
    public function __construct(private readonly FileInfoRepository $repository)
    {
    }

    public function saveCache(FileInfo $fileInfo): void
    {
        if ($this->resolveCache($fileInfo->path, $fileInfo->filter)) {
            return;
        }

        $this->repository->insertUnlessStored($fileInfo);
    }

    public function deleteCaches(array $paths, ?array $filters): void
    {
        $this->repository->deleteByPathsAndFilters($paths, $filters);
    }

    /**
     * @return array<string, FileInfo> the path's original under '' and each variant under its filter
     */
    public function resolveCaches(string $path): array
    {
        return $this->repository->findByPathKeyedByFilter($path);
    }

    public function resolveCache(string $path, ?string $filter = null): ?FileInfo
    {
        return $this->repository->findOneByPathAndFilter($path, $filter);
    }
}
