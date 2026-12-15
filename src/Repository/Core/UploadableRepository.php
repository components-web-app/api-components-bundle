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

use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Silverback\ApiComponentsBundle\Utility\ClassMetadataTrait;

/**
 * @internal
 */
final class UploadableRepository
{
    use ClassMetadataTrait;

    public function __construct(ManagerRegistry $registry)
    {
        $this->initRegistry($registry);
    }

    /**
     * @param ClassMetadata<object> $metadata
     * @param list<string>          $properties
     *
     * @return list<array<string, mixed>> each row's `id`, `path<n>` for the nth property and, with a publication date field, `publishedAt`
     */
    public function findStoredPaths(ClassMetadata $metadata, array $properties, ?string $publicationDateField): array
    {
        $queryBuilder = $this->getEntityManager($metadata->getName())->createQueryBuilder()
            ->select(\sprintf('e.%s AS id', $metadata->getSingleIdentifierFieldName()))
            ->from($metadata->getName(), 'e');
        foreach ($properties as $index => $property) {
            $queryBuilder->addSelect(\sprintf('e.%s AS path%d', $property, $index));
        }
        $this->whereOwnRowHasPath($queryBuilder, $metadata, $properties);
        if (null !== $publicationDateField) {
            $queryBuilder->addSelect(\sprintf('e.%s AS publishedAt', $publicationDateField));
        }

        return $queryBuilder->getQuery()->getResult();
    }

    /**
     * @param ClassMetadata<object> $metadata
     * @param list<string>          $properties
     *
     * @return list<object>
     */
    public function findWithStoredFile(ClassMetadata $metadata, array $properties, int $offset, int $limit): array
    {
        $queryBuilder = $this->getEntityManager($metadata->getName())->createQueryBuilder()
            ->select('e')
            ->from($metadata->getName(), 'e')
            ->orderBy('e.' . $metadata->getSingleIdentifierFieldName())
            ->setMaxResults($limit)
            ->setFirstResult($offset);
        $this->whereOwnRowHasPath($queryBuilder, $metadata, $properties);

        return $queryBuilder->getQuery()->getResult();
    }

    /**
     * @param ClassMetadata<object> $metadata
     * @param list<string>          $properties
     */
    private function whereOwnRowHasPath(QueryBuilder $queryBuilder, ClassMetadata $metadata, array $properties): void
    {
        $hasPath = $queryBuilder->expr()->orX();
        foreach ($properties as $property) {
            $hasPath->add($queryBuilder->expr()->isNotNull('e.' . $property));
        }
        $queryBuilder->where($hasPath);
        if (\count($metadata->subClasses)) {
            $queryBuilder->andWhere(\sprintf('e NOT INSTANCE OF (%s)', implode(', ', $metadata->subClasses)));
        }
    }
}
