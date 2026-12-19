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
use Cwa\ApiBundle\Entity\Core\Route;
use Cwa\ApiBundle\Helper\Route\RouteStatus;
use Cwa\ApiBundle\Utility\RouteSecurityPattern;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Ramsey\Uuid\Exception\InvalidUuidStringException;
use Ramsey\Uuid\Uuid;

/**
 * @author Daniel West <daniel@silverback.is>
 *
 * @method Route|null find($id, $lockMode = null, $lockVersion = null)
 * @method Route|null findOneBy(array $criteria, array $orderBy = null)
 * @method Route[]    findAll()
 * @method Route[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class RouteRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Route::class);
    }

    public function findOneByIdOrPath(string $idOrRoute): ?Route
    {
        $route = $this->findOneBy(['path' => $idOrRoute]);
        if ($route) {
            return $route;
        }

        $stripped = preg_replace('/\.[^.\/]+$/', '', $idOrRoute);
        if ($stripped !== $idOrRoute) {
            $route = $this->findOneBy(['path' => $stripped]);
            if ($route) {
                return $route;
            }
        }

        try {
            $uuid = Uuid::fromString($idOrRoute);

            return $this->find($uuid);
        } catch (InvalidUuidStringException $e) {
        }

        return null;
    }

    public function findNextScheduledChange(\DateTimeInterface $after): ?\DateTimeImmutable
    {
        $result = $this->createQueryBuilder('route')
            ->select(
                'MIN(CASE WHEN route.liveAt > :after THEN route.liveAt ELSE route.liveUntil END) AS byLiveAt',
                'MIN(CASE WHEN route.liveUntil > :after THEN route.liveUntil ELSE route.liveAt END) AS byLiveUntil',
            )
            ->andWhere('route.liveAt > :after OR route.liveUntil > :after')
            ->setParameter('after', $after)
            ->getQuery()
            ->getSingleResult();

        $dates = array_map(
            static fn (mixed $value): \DateTimeImmutable => $value instanceof \DateTimeInterface ? \DateTimeImmutable::createFromInterface($value) : new \DateTimeImmutable((string) $value),
            array_filter([$result['byLiveAt'], $result['byLiveUntil']], static fn (mixed $value): bool => null !== $value),
        );

        return $dates ? min($dates) : null;
    }

    public function findConflicts(string $name, string $path): array
    {
        $queryBuilder = $this->createQueryBuilder('route');
        $expr = $queryBuilder->expr();
        $queryBuilder
            ->andWhere($expr->orX(
                $expr->like('route.path', ':path'),
                $expr->like('route.name', ':name'),
            ))
            ->setParameter('path', $path . '%')
            ->setParameter('name', $name . '%');

        return $queryBuilder->getQuery()->getResult();
    }

    /**
     * @return list<string>
     */
    public function findGatedIds(): array
    {
        $manager = $this->getEntityManager();
        $result = $manager->getConnection()->executeQuery(
            $this->gatedIdsSql($manager),
            ['now' => new \DateTimeImmutable()],
            ['now' => Types::DATETIME_IMMUTABLE]
        );

        return array_values(array_map(static fn ($id) => (string) $id, $result->fetchFirstColumn()));
    }

    /**
     * @return array<string, RouteStatus>
     */
    public function findStatusesOfRoutesNotLive(\DateTimeInterface $now): array
    {
        $manager = $this->getEntityManager();
        $rows = $manager->getConnection()->executeQuery(
            $this->statusesNotLiveSql($manager),
            ['now' => \DateTimeImmutable::createFromInterface($now)],
            ['now' => Types::DATETIME_IMMUTABLE]
        )->fetchAllKeyValue();

        return array_map(static fn (int|string $rank): RouteStatus => match ((int) $rank) {
            3 => RouteStatus::NotLive,
            2 => RouteStatus::Ended,
            default => RouteStatus::Scheduled,
        }, $rows);
    }

    public function createPathsShortestFirstQueryBuilder(?int $limit): QueryBuilder
    {
        return $this->getEntityManager()->createQueryBuilder()
            ->select('route.path')
            ->addSelect('LENGTH(route.path) AS HIDDEN path_length')
            ->from(Route::class, 'route')
            ->orderBy('path_length')
            ->addOrderBy('route.path')
            ->setMaxResults($limit);
    }

    /**
     * @param non-empty-list<string> $patterns
     *
     * @return list<string>
     */
    public function findIdsMatchingAnyPattern(array $patterns): array
    {
        $manager = $this->getEntityManager();
        $metadata = $manager->getClassMetadata(Route::class);
        $connection = $manager->getConnection();
        [$condition, $parameters] = self::matchAnyPattern($connection->getDatabasePlatform(), $metadata->getColumnName('path'), $patterns);

        $sql = \sprintf('SELECT %s FROM %s WHERE %s', $metadata->getSingleIdentifierColumnName(), $metadata->getTableName(), $condition);

        return array_map(static fn ($id): string => (string) $id, $connection->executeQuery($sql, $parameters)->fetchFirstColumn());
    }

    /**
     * @param non-empty-list<string> $patterns
     * @param list<string>           $gatedRouteIds
     *
     * @return list<string>
     */
    public function findIdsMatchingAnyPatternNotReachedFromALiveRoute(array $patterns, array $gatedRouteIds): array
    {
        $manager = $this->getEntityManager();
        $route = $manager->getClassMetadata(Route::class);
        $routeTable = $route->getTableName();
        $routeId = $route->getSingleIdentifierColumnName();
        $liveAt = $route->getColumnName('liveAt');
        $liveUntil = $route->getColumnName('liveUntil');

        $page = $manager->getClassMetadata(Page::class);
        $pageTable = $page->getTableName();
        $pageId = $page->getSingleIdentifierColumnName();
        $pageRoute = $page->getSingleAssociationJoinColumnName('route');
        $pageParentPage = $page->getSingleAssociationJoinColumnName('parentPage');
        $pageParentPageData = $page->getSingleAssociationJoinColumnName('parentPageData');

        $pageData = $manager->getClassMetadata(AbstractPageData::class);
        $pageDataTable = $pageData->getTableName();
        $pageDataId = $pageData->getSingleIdentifierColumnName();
        $pageDataRoute = $pageData->getSingleAssociationJoinColumnName('route');
        $pageDataParentPage = $pageData->getSingleAssociationJoinColumnName('parentPage');
        $pageDataParentPageData = $pageData->getSingleAssociationJoinColumnName('parentPageData');
        $pageDataTemplate = $pageData->getSingleAssociationJoinColumnName('page');

        $connection = $manager->getConnection();
        [$isRestricted, $parameters] = self::matchAnyPattern($connection->getDatabasePlatform(), 'r.' . $route->getColumnName('path'), $patterns);
        $parameters['now'] = new \DateTimeImmutable();
        $types = ['now' => Types::DATETIME_IMMUTABLE];
        $isNotGated = '';
        if ($gatedRouteIds) {
            $isNotGated = "AND r.$routeId NOT IN (:gated)";
            $parameters['gated'] = $gatedRouteIds;
            $types['gated'] = ArrayParameterType::STRING;
        }

        $sql = <<<SQL
            WITH RECURSIVE cwa_reached (page_id, page_data_id) AS (
                SELECT p.$pageId, d.$pageDataId
                FROM $routeTable r
                LEFT JOIN $pageTable p ON p.$pageRoute = r.$routeId
                LEFT JOIN $pageDataTable d ON d.$pageDataRoute = r.$routeId
                WHERE r.$liveAt <= :now AND (r.$liveUntil IS NULL OR r.$liveUntil > :now) AND NOT $isRestricted $isNotGated
                UNION
                SELECT COALESCE(p.$pageParentPage, d.$pageDataParentPage),
                       COALESCE(p.$pageParentPageData, d.$pageDataParentPageData)
                FROM cwa_reached a
                LEFT JOIN $pageTable p ON p.$pageId = a.page_id
                LEFT JOIN $pageDataTable d ON d.$pageDataId = a.page_data_id
                WHERE a.page_id IS NOT NULL OR a.page_data_id IS NOT NULL
            )
            SELECT r.$routeId
            FROM $routeTable r
            LEFT JOIN $pageTable p ON p.$pageRoute = r.$routeId
            WHERE $isRestricted AND (
                p.$pageId IS NULL OR (
                    p.$pageId NOT IN (SELECT a.page_id FROM cwa_reached a WHERE a.page_id IS NOT NULL)
                    AND p.$pageId NOT IN (SELECT d.$pageDataTemplate FROM cwa_reached a INNER JOIN $pageDataTable d ON d.$pageDataId = a.page_data_id WHERE d.$pageDataTemplate IS NOT NULL)
                )
            )
            SQL;

        return array_map(static fn ($id): string => (string) $id, $connection->executeQuery($sql, $parameters, $types)->fetchFirstColumn());
    }

    private function gatedIdsSql(EntityManagerInterface $manager): string
    {
        $routeMetadata = $manager->getClassMetadata(Route::class);
        $liveAt = $routeMetadata->getColumnName('liveAt');
        $liveUntil = $routeMetadata->getColumnName('liveUntil');

        return <<<SQL
            {$this->ancestorRoutesSql($manager)}
            SELECT DISTINCT c.route_id
            FROM cwa_ancestor_route c
            WHERE c.$liveAt IS NULL OR c.$liveAt > :now OR c.$liveUntil <= :now
            SQL;
    }

    private function statusesNotLiveSql(EntityManagerInterface $manager): string
    {
        $routeMetadata = $manager->getClassMetadata(Route::class);
        $routeTable = $routeMetadata->getTableName();
        $routeId = $routeMetadata->getSingleIdentifierColumnName();
        $liveAt = $routeMetadata->getColumnName('liveAt');
        $liveUntil = $routeMetadata->getColumnName('liveUntil');

        return <<<SQL
            {$this->ancestorRoutesSql($manager)}
            SELECT c.route_id, MAX(CASE WHEN c.$liveAt IS NULL THEN 3 WHEN c.$liveUntil <= :now THEN 2 ELSE 1 END) AS status
            FROM (
                SELECT r.$routeId AS route_id, r.$liveAt, r.$liveUntil FROM $routeTable r
                UNION ALL
                SELECT ancestor.route_id, ancestor.$liveAt, ancestor.$liveUntil FROM cwa_ancestor_route ancestor
            ) c
            WHERE c.$liveAt IS NULL OR c.$liveAt > :now OR c.$liveUntil <= :now
            GROUP BY c.route_id
            SQL;
    }

    private function ancestorRoutesSql(EntityManagerInterface $manager): string
    {
        $routeMetadata = $manager->getClassMetadata(Route::class);
        $pageMetadata = $manager->getClassMetadata(Page::class);
        $pageDataMetadata = $manager->getClassMetadata(AbstractPageData::class);

        $routeTable = $routeMetadata->getTableName();
        $routeId = $routeMetadata->getSingleIdentifierColumnName();
        $routeLiveAt = $routeMetadata->getColumnName('liveAt');
        $routeLiveUntil = $routeMetadata->getColumnName('liveUntil');

        $pageTable = $pageMetadata->getTableName();
        $pageId = $pageMetadata->getSingleIdentifierColumnName();
        $pageRoute = $pageMetadata->getSingleAssociationJoinColumnName('route');
        $pageParentPage = $pageMetadata->getSingleAssociationJoinColumnName('parentPage');
        $pageParentPageData = $pageMetadata->getSingleAssociationJoinColumnName('parentPageData');

        $pageDataTable = $pageDataMetadata->getTableName();
        $pageDataId = $pageDataMetadata->getSingleIdentifierColumnName();
        $pageDataRoute = $pageDataMetadata->getSingleAssociationJoinColumnName('route');
        $pageDataParentPage = $pageDataMetadata->getSingleAssociationJoinColumnName('parentPage');
        $pageDataParentPageData = $pageDataMetadata->getSingleAssociationJoinColumnName('parentPageData');

        return <<<SQL
            WITH RECURSIVE cwa_route_ancestor (route_id, parent_page_id, parent_page_data_id) AS (
                SELECT r.$routeId,
                       COALESCE(p.$pageParentPage, d.$pageDataParentPage),
                       COALESCE(p.$pageParentPageData, d.$pageDataParentPageData)
                FROM $routeTable r
                LEFT JOIN $pageTable p ON p.$pageRoute = r.$routeId
                LEFT JOIN $pageDataTable d ON d.$pageDataRoute = r.$routeId
                UNION
                SELECT a.route_id,
                       COALESCE(p.$pageParentPage, d.$pageDataParentPage),
                       COALESCE(p.$pageParentPageData, d.$pageDataParentPageData)
                FROM cwa_route_ancestor a
                LEFT JOIN $pageTable p ON p.$pageId = a.parent_page_id
                LEFT JOIN $pageDataTable d ON d.$pageDataId = a.parent_page_data_id
                WHERE a.parent_page_id IS NOT NULL OR a.parent_page_data_id IS NOT NULL
            ),
            cwa_ancestor_route AS (
                SELECT a.route_id, ar.$routeLiveAt, ar.$routeLiveUntil
                FROM cwa_route_ancestor a
                LEFT JOIN $pageTable p ON p.$pageId = a.parent_page_id
                LEFT JOIN $pageDataTable d ON d.$pageDataId = a.parent_page_data_id
                INNER JOIN $routeTable ar ON ar.$routeId = COALESCE(p.$pageRoute, d.$pageDataRoute)
            )
            SQL;
    }

    /**
     * @param non-empty-list<string> $patterns
     *
     * @return array{string, array<string, string>}
     */
    private static function matchAnyPattern(AbstractPlatform $platform, string $column, array $patterns): array
    {
        $conditions = [];
        $parameters = [];
        foreach ($patterns as $index => $pattern) {
            $conditions[] = RouteSecurityPattern::sqlCondition($platform, $column, ':pattern_' . $index);
            $parameters['pattern_' . $index] = RouteSecurityPattern::sqlParameter($platform, $pattern);
        }

        return ['(' . implode(' OR ', $conditions) . ')', $parameters];
    }
}
