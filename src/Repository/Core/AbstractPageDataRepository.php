<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Repository\Core;

use Cwa\ApiBundle\Entity\Core\AbstractPageData;
use Cwa\ApiBundle\Entity\Core\Page;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @author Daniel West <daniel@silverback.is>
 *
 * @method AbstractPageData|null find($id, $lockMode = null, $lockVersion = null)
 * @method AbstractPageData|null findOneBy(array $criteria, array $orderBy = null)
 * @method AbstractPageData[]    findAll()
 * @method AbstractPageData[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class AbstractPageDataRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AbstractPageData::class);
    }

    /**
     * @param array<string, Page> $templates
     *
     * @return array<string, int>
     */
    public function countByTemplate(array $templates): array
    {
        return array_map(intval(...), array_column($this->getEntityManager()->createQueryBuilder()
            ->select('IDENTITY(pd.page) AS page', 'COUNT(pd.id) AS total')
            ->from(AbstractPageData::class, 'pd')
            ->andWhere('pd.page IN (:pages)')
            ->setParameter('pages', $templates)
            ->groupBy('pd.page')
            ->getQuery()
            ->getScalarResult(), 'total', 'page'));
    }

    /**
     * @param iterable<Page> $templates
     *
     * @return list<AbstractPageData>
     */
    public function findByTemplates(iterable $templates): array
    {
        $qb = $this->getEntityManager()->createQueryBuilder();
        $expr = $qb->expr();
        $qb
            ->select('pd')
            ->from(AbstractPageData::class, 'pd');
        foreach ($templates as $x => $page) {
            $paramName = 'page_' . $x;
            $qb->setParameter($paramName, $page);
            $qb->orWhere($expr->eq('pd.page', ":$paramName"));
        }

        return $qb->getQuery()->getResult() ?: [];
    }

    /**
     * @param class-string<AbstractPageData> $pageDataClass
     * @param iterable<string>               $properties
     *
     * @return list<AbstractPageData>
     */
    public function findHoldingComponentInAnyOf(string $pageDataClass, iterable $properties, object $component): array
    {
        $qb = $this->getEntityManager()->createQueryBuilder();
        $expr = $qb->expr();
        $qb
            ->select('pd')
            ->from($pageDataClass, 'pd')
            ->setParameter('component', $component);
        foreach ($properties as $property) {
            $qb->orWhere($expr->eq('pd.' . $property, ':component'));
        }

        return $qb->getQuery()->getResult() ?: [];
    }

    /**
     * @param class-string<AbstractPageData> $pageDataClass
     * @param list<string>                   $properties
     * @param list<string>                   $componentIds
     *
     * @return list<array{pageData: AbstractPageData, components: list<string>}>
     */
    public function findHoldingAnyOfComponents(string $pageDataClass, array $properties, array $componentIds): array
    {
        $qb = $this->getEntityManager()->createQueryBuilder()
            ->select('pd AS pageData')
            ->from($pageDataClass, 'pd')
            ->setParameter('components', $componentIds, ArrayParameterType::STRING);
        foreach ($properties as $property) {
            $qb->addSelect(\sprintf('IDENTITY(pd.%1$s) AS held_%1$s', $property))->orWhere(\sprintf('pd.%s IN (:components)', $property));
        }

        $holding = [];
        foreach ($qb->getQuery()->getResult() as $row) {
            $holding[] = ['pageData' => $row['pageData'], 'components' => array_values(array_filter(\array_slice($row, 1)))];
        }

        return $holding;
    }

    /**
     * @param class-string<AbstractPageData> $pageDataClass
     */
    public function findLatestReferenceTo(string $pageDataClass): ?AbstractPageData
    {
        $subClasses = $this->getEntityManager()->getClassMetadata($pageDataClass)->subClasses;
        $qb = $this->getEntityManager()->createQueryBuilder()
            ->select('pd.id')
            ->from($pageDataClass, 'pd')
            ->orderBy('pd.createdAt', 'DESC')
            ->addOrderBy('pd.id', 'DESC')
            ->setMaxResults(1);
        if ([] !== $subClasses) {
            $qb->where(\sprintf('pd NOT INSTANCE OF (%s)', implode(', ', $subClasses)));
        }
        $latest = $qb->getQuery()->getOneOrNullResult();

        return null === $latest ? null : $this->getEntityManager()->getReference($pageDataClass, $latest['id']);
    }
}
