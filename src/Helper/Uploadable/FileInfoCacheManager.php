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

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use Silverback\ApiComponentsBundle\Entity\Core\FileInfo;
use Silverback\ApiComponentsBundle\Repository\Core\FileInfoRepository;

/**
 * @internal
 */
class FileInfoCacheManager
{
    private EntityManagerInterface $entityManager;
    private FileInfoRepository $repository;

    public function __construct(EntityManagerInterface $entityManager, FileInfoRepository $fileInfoRepository)
    {
        $this->entityManager = $entityManager;
        $this->repository = $fileInfoRepository;
    }

    public function saveCache(FileInfo $fileInfo): void
    {
        if ($this->resolveCache($fileInfo->path, $fileInfo->filter)) {
            return;
        }

        $classMetadata = $this->entityManager->getClassMetadata(FileInfo::class);
        $data = [];
        $types = [];
        foreach ($classMetadata->getFieldNames() as $fieldName) {
            $column = $classMetadata->getColumnName($fieldName);
            $data[$column] = $classMetadata->isIdentifier($fieldName) ? Uuid::uuid4() : $classMetadata->getFieldValue($fileInfo, $fieldName);
            $types[$column] = $classMetadata->getTypeOfField($fieldName);
        }

        try {
            $this->entityManager->getConnection()->insert($classMetadata->getTableName(), $data, $types);
        } catch (UniqueConstraintViolationException) {
        }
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
