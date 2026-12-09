<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Doctrine\Extension\ORM;

use ApiPlatform\Doctrine\Orm\Extension\QueryCollectionExtensionInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\ResourceAccessCheckerInterface;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractPageData;
use Silverback\ApiComponentsBundle\Entity\Core\Page;
use Silverback\ApiComponentsBundle\Entity\Core\RoutableInterface;
use Silverback\ApiComponentsBundle\Entity\Core\Route;
use Silverback\ApiComponentsBundle\Helper\Route\RouteAncestorGateResolver;
use Silverback\ApiComponentsBundle\Security\Voter\AbstractRoutableVoter;
use Silverback\ApiComponentsBundle\Utility\PublicationDate;

/**
 * @author Daniel West <daniel@silverback.is>
 */
final class RoutableExtension implements QueryCollectionExtensionInterface
{
    use RouteSecurityTrait;

    private const string READ_PAGE = "is_granted('" . AbstractRoutableVoter::READ_ROUTABLE . "', object)";

    private ?string $securityStr;
    private ResourceAccessCheckerInterface $resourceAccessChecker;

    public function __construct(?string $securityStr, ResourceAccessCheckerInterface $resourceAccessChecker, private readonly RouteAncestorGateResolver $routeAncestorGateResolver, private readonly ?array $config = null)
    {
        $this->securityStr = $securityStr;
        $this->resourceAccessChecker = $resourceAccessChecker;
    }

    public function applyToCollection(QueryBuilder $queryBuilder, QueryNameGeneratorInterface $queryNameGenerator, string $resourceClass, ?Operation $operation = null, array $context = []): void
    {
        if (!$this->securityStr) {
            return;
        }

        $refl = new \ReflectionClass($resourceClass);
        if (!$refl->implementsInterface(RoutableInterface::class)) {
            return;
        }

        if ($this->resourceAccessChecker->isGranted($resourceClass, $this->securityStr)) {
            return;
        }

        $alias = $queryBuilder->getRootAliases()[0];
        $routeAlias = $queryNameGenerator->generateJoinAlias('route');
        $queryBuilder->innerJoin("$alias.route", $routeAlias);
        PublicationDate::andWhereActive($queryBuilder, $routeAlias, 'liveAt');
        PublicationDate::andWhereNotEnded($queryBuilder, $routeAlias, 'liveUntil');
        $gatedRouteIds = $this->routeAncestorGateResolver->getGatedRouteIds();
        $patterns = $this->getDeniedPatterns();
        $restrictedRouteIds = $patterns ? $this->fetchRestrictedRouteIds($queryBuilder->getEntityManager(), $patterns, $gatedRouteIds) : [];
        if ([] !== $restrictedRouteIds && is_a($resourceClass, Page::class, true)) {
            $restrictedRouteIds = array_diff($restrictedRouteIds, $this->findReadableTemplateRouteIds($queryBuilder->getEntityManager(), $restrictedRouteIds));
        }
        $this->andWhereRouteNotIn($queryBuilder, $queryNameGenerator, $routeAlias, [...$gatedRouteIds, ...$restrictedRouteIds]);
    }

    /**
     * @param non-empty-list<string> $restrictedRouteIds
     *
     * @return array<string>
     */
    private function findReadableTemplateRouteIds(EntityManagerInterface $manager, array $restrictedRouteIds): array
    {
        $templates = $manager->createQueryBuilder()
            ->select('template')
            ->from(Page::class, 'template')
            ->where('template.route IN (:routes)')
            ->andWhere(\sprintf('EXISTS (SELECT pageData.id FROM %s pageData WHERE pageData.page = template AND pageData.route IS NULL)', AbstractPageData::class))
            ->setParameter('routes', $restrictedRouteIds)
            ->getQuery()
            ->getResult();
        $readable = array_filter($templates, fn (Page $template): bool => $this->resourceAccessChecker->isGranted(Page::class, self::READ_PAGE, ['object' => $template]));

        return array_map(static fn (Page $template): string => (string) $template->getRoute()?->getId(), $readable);
    }

    /**
     * @param non-empty-list<string> $patterns
     * @param list<string>           $gatedRouteIds
     *
     * @return list<string>
     */
    private function fetchRestrictedRouteIds(EntityManagerInterface $manager, array $patterns, array $gatedRouteIds): array
    {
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
        [$isRestricted, $parameters] = $this->matchAnyPattern($connection->getDatabasePlatform(), 'r.' . $route->getColumnName('path'), $patterns);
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
}
