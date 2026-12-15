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
use Doctrine\Persistence\ManagerRegistry;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractPageData;
use Silverback\ApiComponentsBundle\Entity\Core\Page;

/**
 * @author Daniel West <daniel@silverback.is>
 *
 * @extends ServiceEntityRepository<Page>
 */
class PageRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Page::class);
    }

    /**
     * @param non-empty-list<string> $routeIds
     *
     * @return list<Page>
     */
    public function findTemplatesWithRoutelessPageDataRoutedBy(array $routeIds): array
    {
        return $this->getEntityManager()->createQueryBuilder()
            ->select('template')
            ->from(Page::class, 'template')
            ->where('template.route IN (:routes)')
            ->andWhere(\sprintf('EXISTS (SELECT pageData.id FROM %s pageData WHERE pageData.page = template AND pageData.route IS NULL)', AbstractPageData::class))
            ->setParameter('routes', $routeIds)
            ->getQuery()
            ->getResult();
    }

    /**
     * @return iterable<string, string>
     */
    public function iterateStoredUiComponents(): iterable
    {
        $metadata = $this->getEntityManager()->getClassMetadata(Page::class);
        $id = $metadata->getColumnName('id');
        $uiComponent = $metadata->getColumnName('uiComponent');
        foreach ($this->getEntityManager()->getConnection()->iterateAssociative(\sprintf('SELECT %s AS id, %s AS ui_component FROM %s WHERE %s IS NOT NULL', $id, $uiComponent, $metadata->getTableName(), $uiComponent)) as $row) {
            yield (string) $row['id'] => $row['ui_component'];
        }
    }

    public function storeUiComponent(string $pageId, string $uiComponent): void
    {
        $metadata = $this->getEntityManager()->getClassMetadata(Page::class);
        $this->getEntityManager()->getConnection()->update($metadata->getTableName(), [$metadata->getColumnName('uiComponent') => $uiComponent], [$metadata->getColumnName('id') => $pageId]);
    }
}
