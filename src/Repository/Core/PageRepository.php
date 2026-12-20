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
use Cwa\ApiBundle\Entity\Core\ComponentPosition;
use Cwa\ApiBundle\Entity\Core\Page;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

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
     * @param class-string<AbstractPageData> $pageDataClass
     *
     * @return list<Page>
     */
    public function findTemplatesOf(string $pageDataClass): array
    {
        $subClasses = $this->getEntityManager()->getClassMetadata($pageDataClass)->subClasses;

        return $this->getEntityManager()->createQueryBuilder()
            ->select('template')
            ->from(Page::class, 'template')
            ->where('template.isTemplate = true')
            ->andWhere(\sprintf(
                'template.id IN (SELECT IDENTITY(pageData.page) FROM %s pageData%s) OR template.id IN (SELECT page.id FROM %s position JOIN position.componentGroup componentGroup JOIN componentGroup.pages page WHERE position.pageDataClass = :pageDataClass)',
                $pageDataClass,
                [] === $subClasses ? '' : \sprintf(' WHERE pageData NOT INSTANCE OF (%s)', implode(', ', $subClasses)),
                ComponentPosition::class,
            ))
            ->setParameter('pageDataClass', $pageDataClass)
            ->orderBy('template.reference', 'ASC')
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
