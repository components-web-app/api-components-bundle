<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Repository\Core;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\Persistence\ManagerRegistry;
use Ramsey\Uuid\Uuid;
use Silverback\ApiComponentsBundle\Entity\Core\FileInfo;

/**
 * @author Daniel West <daniel@silverback.is>
 *
 * @method FileInfo|null find($id, $lockMode = null, $lockVersion = null)
 * @method FileInfo|null findOneBy(array $criteria, array $orderBy = null)
 * @method FileInfo[]    findAll()
 * @method FileInfo[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class FileInfoRepository extends ServiceEntityRepository
{
    private const int DELETE_BATCH_SIZE = 500;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, FileInfo::class);
    }

    public function findOneByPathAndFilter(string $path, ?string $filter): ?FileInfo
    {
        return $this->findOneBy(
            [
                'path' => $path,
                'storedFilter' => $filter ?? '',
            ]
        );
    }

    /**
     * @return array<string, FileInfo> the path's original under '' and each variant under its filter
     */
    public function findByPathKeyedByFilter(string $path): array
    {
        $fileInfos = [];
        foreach ($this->findBy(['path' => $path]) as $fileInfo) {
            $fileInfos[$fileInfo->filter ?? ''] = $fileInfo;
        }

        return $fileInfos;
    }

    /**
     * @return list<string>
     */
    public function findPaths(): array
    {
        return array_values(array_map('strval', $this->createQueryBuilder('f')
            ->select('DISTINCT f.path')
            ->getQuery()
            ->getSingleColumnResult()));
    }

    /**
     * @return array<string, array{mimeType: string, fileSize: int, width: ?int, height: ?int}>
     */
    public function findOriginalsByPath(): array
    {
        $originals = [];
        $rows = $this->createQueryBuilder('f')
            ->select('f.path', 'f.mimeType', 'f.fileSize', 'f.width', 'f.height')
            ->where("f.storedFilter = ''")
            ->getQuery()
            ->getArrayResult();
        foreach ($rows as $row) {
            $originals[(string) $row['path']] = [
                'mimeType' => (string) $row['mimeType'],
                'fileSize' => (int) $row['fileSize'],
                'width' => null === $row['width'] ? null : (int) $row['width'],
                'height' => null === $row['height'] ? null : (int) $row['height'],
            ];
        }

        return $originals;
    }

    public function deleteByPathsAndFilters(array $paths, ?array $filters): void
    {
        if ([] === $filters) {
            return;
        }

        $queryBuilder = $this->getEntityManager()->createQueryBuilder()->delete(FileInfo::class, 'f');
        if ([] !== $paths) {
            $queryBuilder->andWhere('f.path IN (:paths)')->setParameter('paths', $paths);
        }
        if (null === $filters) {
            $queryBuilder->andWhere("f.storedFilter <> ''");
        } else {
            $queryBuilder->andWhere('f.storedFilter IN (:filters)')->setParameter('filters', array_map(static fn (?string $filter): string => $filter ?? '', $filters));
        }

        $queryBuilder->getQuery()->execute();
    }

    public function insertUnlessStored(FileInfo $fileInfo): void
    {
        $classMetadata = $this->getEntityManager()->getClassMetadata(FileInfo::class);
        $data = [];
        $types = [];
        foreach ($classMetadata->getFieldNames() as $fieldName) {
            $column = $classMetadata->getColumnName($fieldName);
            $data[$column] = $classMetadata->isIdentifier($fieldName) ? Uuid::uuid4() : $classMetadata->getFieldValue($fileInfo, $fieldName);
            $types[$column] = $classMetadata->getTypeOfField($fieldName);
        }

        try {
            $this->getEntityManager()->getConnection()->insert($classMetadata->getTableName(), $data, $types);
        } catch (UniqueConstraintViolationException) {
        }
    }

    public function setEmptyFilterWhereNull(): int
    {
        $classMetadata = $this->getEntityManager()->getClassMetadata(FileInfo::class);
        $filter = $classMetadata->getColumnName('storedFilter');

        return (int) $this->getEntityManager()->getConnection()->executeStatement(\sprintf("UPDATE %s SET %s = '' WHERE %s IS NULL", $classMetadata->getTableName(), $filter, $filter));
    }

    /**
     * @return iterable<array{id: mixed, path: mixed, filter: mixed}>
     */
    public function iterateIdsPathsAndFiltersById(): iterable
    {
        $classMetadata = $this->getEntityManager()->getClassMetadata(FileInfo::class);
        $id = $classMetadata->getColumnName('id');

        return $this->getEntityManager()->getConnection()->iterateAssociative(\sprintf('SELECT %s AS id, %s AS path, %s AS filter FROM %s ORDER BY %s', $id, $classMetadata->getColumnName('path'), $classMetadata->getColumnName('storedFilter'), $classMetadata->getTableName(), $id));
    }

    /**
     * @param list<string> $ids
     */
    public function deleteByIds(array $ids): void
    {
        $classMetadata = $this->getEntityManager()->getClassMetadata(FileInfo::class);
        foreach (array_chunk($ids, self::DELETE_BATCH_SIZE) as $batch) {
            $this->getEntityManager()->getConnection()->executeStatement(\sprintf('DELETE FROM %s WHERE %s IN (?)', $classMetadata->getTableName(), $classMetadata->getColumnName('id')), [$batch], [ArrayParameterType::STRING]);
        }
    }
}
