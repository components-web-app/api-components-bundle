<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\HttpCache;

use ApiPlatform\Metadata\ResourceAccessCheckerInterface;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Silverback\ApiComponentsBundle\Entity\Component\Collection;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractComponent;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractPageData;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentGroup;
use Silverback\ApiComponentsBundle\Entity\Core\Layout;
use Silverback\ApiComponentsBundle\Entity\Core\Page;
use Silverback\ApiComponentsBundle\Entity\Core\Route;
use Silverback\ApiComponentsBundle\Utility\PublicationDate;
use Silverback\ApiComponentsBundle\Utility\RouteSecurityPattern;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * @phpstan-import-type PageRow from PublicContent
 *
 * @author Daniel West <daniel@silverback.is>
 */
final class PublicContentReader
{
    public const int CHUNK_SIZE = 500;

    /**
     * @param list<array{route: string, security: string}> $routeSecurity
     */
    public function __construct(
        private readonly ResourceAccessCheckerInterface $resourceAccessChecker,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly array $routeSecurity = [],
        private readonly int $chunkSize = self::CHUNK_SIZE,
    ) {
    }

    public function dependsOnRoutePaths(): bool
    {
        return [] !== $this->routeSecurity;
    }

    public function read(EntityManagerInterface $entityManager): PublicContent
    {
        $restrictedPatterns = $this->patternsDeniedAnonymously();
        $pages = [];

        $query = $this->selectPages($entityManager, Page::class)->addSelect('IDENTITY(p.layout) AS layout')->getQuery();
        foreach ($query->getResult() as $row) {
            $pages[(string) $row['id']] = $this->toPage($row, Page::class, $restrictedPatterns);
        }

        [$classes, $type] = $this->classCase($entityManager, AbstractPageData::class, 'p');
        $query = $this->selectPages($entityManager, AbstractPageData::class)->addSelect('IDENTITY(p.page) AS template', $type)->getQuery();
        foreach ($query->getResult() as $row) {
            $pages[(string) $row['id']] = $this->toPage($row, $classes[$row['type']], $restrictedPatterns);
        }

        return new PublicContent($pages);
    }

    /**
     * @param list<string> $ids
     *
     * @return array<string, class-string>
     */
    public function findComponents(EntityManagerInterface $entityManager, array $ids): array
    {
        return $this->findComponentClasses($entityManager, $ids, static fn (QueryBuilder $queryBuilder): QueryBuilder => $queryBuilder
            ->from(AbstractComponent::class, 'c')
            ->where('c.id IN (:ids)'));
    }

    /**
     * @param class-string<Page|Layout|AbstractComponent|ComponentGroup> $ownerClass
     * @param list<string>                                               $ownerIds
     *
     * @return array<string, class-string>
     */
    public function findComponentsPlacedIn(EntityManagerInterface $entityManager, string $ownerClass, array $ownerIds): array
    {
        return $this->findComponentClasses($entityManager, $ownerIds, static function (QueryBuilder $queryBuilder) use ($ownerClass): QueryBuilder {
            $group = 'o';
            $queryBuilder->from($ownerClass, 'o');
            if (ComponentGroup::class !== $ownerClass) {
                $group = 'g';
                $queryBuilder->innerJoin('o.componentGroups', 'g');
            }

            return $queryBuilder
                ->innerJoin($group . '.componentPositions', 'cp')
                ->innerJoin('cp.component', 'c')
                ->where('o.id IN (:ids)');
        });
    }

    /**
     * @param array<string, class-string> $pageData
     *
     * @return list<string>
     */
    public function findComponentIdsHeldBy(EntityManagerInterface $entityManager, array $pageData): array
    {
        $componentIds = [];
        foreach (array_unique($pageData) as $class) {
            $metadata = $entityManager->getClassMetadata($class);
            $fields = array_filter(
                $metadata->getAssociationNames(),
                static fn (string $field): bool => $metadata->isAssociationWithSingleJoinColumn($field) && is_a($metadata->getAssociationTargetClass($field), AbstractComponent::class, true),
            );
            if ([] === $fields) {
                continue;
            }
            foreach (array_chunk(array_keys($pageData, $class, true), $this->chunkSize) as $ids) {
                $rows = $entityManager->createQueryBuilder()
                    ->select(...array_map(static fn (string $field): string => \sprintf('IDENTITY(p.%s)', $field), array_values($fields)))
                    ->from($class, 'p')
                    ->where('p.id IN (:ids)')
                    ->setParameter('ids', $ids, ArrayParameterType::STRING)
                    ->getQuery()
                    ->getResult();
                foreach ($rows as $row) {
                    array_push($componentIds, ...array_values(array_filter($row)));
                }
            }
        }

        return $componentIds;
    }

    /**
     * @param list<string> $resourceIris
     *
     * @return list<string>
     */
    public function findCollectionComponentIds(EntityManagerInterface $entityManager, array $resourceIris): array
    {
        $rows = $entityManager->createQueryBuilder()
            ->select('c.id AS id')
            ->from(Collection::class, 'c')
            ->where('c.resourceIri IN (:iris)')
            ->setParameter('iris', $resourceIris, ArrayParameterType::STRING)
            ->getQuery()
            ->getResult();

        return array_map(static fn (array $row): string => (string) $row['id'], $rows);
    }

    /**
     * @param class-string $class
     */
    private function selectPages(EntityManagerInterface $entityManager, string $class): QueryBuilder
    {
        return $entityManager->createQueryBuilder()
            ->select('p.id AS id', 'IDENTITY(p.parentPage) AS parentPage', 'IDENTITY(p.parentPageData) AS parentPageData', 'p.isReachableWithoutRoute AS isReachableWithoutRoute', 'r.path AS routePath', 'r.liveAt AS liveAt', 'r.liveUntil AS liveUntil')
            ->from($class, 'p')
            ->leftJoin('p.route', 'r');
    }

    /**
     * @param array<string, mixed> $row
     * @param class-string         $class
     * @param list<string>         $restrictedPatterns
     *
     * @return PageRow
     */
    private function toPage(array $row, string $class, array $restrictedPatterns): array
    {
        $path = $row['routePath'];

        return [
            'class' => $class,
            'parent' => $row['parentPage'] ?? $row['parentPageData'],
            'template' => $row['template'] ?? null,
            'layout' => $row['layout'] ?? null,
            'routePath' => $path,
            'routeIsLive' => PublicationDate::isWithin($row['liveAt'], $row['liveUntil']),
            'routeIsRestricted' => null !== $path && array_any($restrictedPatterns, static fn (string $pattern): bool => RouteSecurityPattern::matches($pattern, $path)),
            'isReachableWithoutRoute' => $row['isReachableWithoutRoute'],
        ];
    }

    /**
     * @return list<string>
     */
    private function patternsDeniedAnonymously(): array
    {
        $token = $this->tokenStorage->getToken();
        $this->tokenStorage->setToken(null);

        try {
            $denied = array_filter($this->routeSecurity, fn (array $rule): bool => !$this->resourceAccessChecker->isGranted(Route::class, $rule['security']));
        } finally {
            $this->tokenStorage->setToken($token);
        }

        return array_column($denied, 'route');
    }

    /**
     * @param list<string>                         $ids
     * @param \Closure(QueryBuilder): QueryBuilder $from
     *
     * @return array<string, class-string>
     */
    private function findComponentClasses(EntityManagerInterface $entityManager, array $ids, \Closure $from): array
    {
        if ([] === $ids) {
            return [];
        }

        [$classes, $type] = $this->classCase($entityManager, AbstractComponent::class, 'c');
        $components = [];
        foreach (array_chunk($ids, $this->chunkSize) as $chunk) {
            $rows = $from($entityManager->createQueryBuilder()->select('c.id AS id', $type))
                ->setParameter('ids', $chunk, ArrayParameterType::STRING)
                ->getQuery()
                ->getResult();
            foreach ($rows as $row) {
                $components[(string) $row['id']] = $classes[$row['type']];
            }
        }

        return $components;
    }

    /**
     * @param class-string $root
     *
     * @return array{list<class-string>, string}
     */
    private function classCase(EntityManagerInterface $entityManager, string $root, string $alias): array
    {
        $classes = array_values($entityManager->getClassMetadata($root)->discriminatorMap);
        usort($classes, static fn (string $a, string $b): int => \count(class_parents($b)) <=> \count(class_parents($a)));
        $case = 'CASE';
        foreach ($classes as $index => $class) {
            $case .= \sprintf(' WHEN %s INSTANCE OF %s THEN %d', $alias, $class, $index);
        }

        return [$classes, $case . \sprintf(' ELSE %d END AS type', \count($classes) - 1)];
    }
}
