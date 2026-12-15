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
use Silverback\ApiComponentsBundle\AttributeReader\PublishableAttributeReader;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractComponent;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractPageData;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentGroup;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentPosition;
use Silverback\ApiComponentsBundle\Utility\ClassMetadataTrait;

/**
 * @internal
 */
final class OrphanCandidateRepository
{
    use ClassMetadataTrait;

    public function __construct(
        ManagerRegistry $registry,
        private readonly PublishableAttributeReader $publishableAttributeReader,
    ) {
        $this->initRegistry($registry);
    }

    /**
     * @return array<string, array{id: mixed, owners: list<string>}>
     */
    public function findUnanchoredGroups(): array
    {
        $entityManager = $this->getEntityManager(ComponentGroup::class);
        $rows = $entityManager->createQueryBuilder()
            ->select('g.id AS id', 'o.id AS owner')
            ->from(ComponentGroup::class, 'g')
            ->leftJoin('g.components', 'o')
            ->andWhere('g.pages IS EMPTY')
            ->andWhere('g.layouts IS EMPTY')
            ->getQuery()
            ->getResult();

        $groups = [];
        foreach ($rows as $row) {
            $groups[(string) $row['id']]['id'] = $row['id'];
            $groups[(string) $row['id']]['owners'] ??= [];
            if (null !== $row['owner']) {
                $groups[(string) $row['id']]['owners'][] = (string) $row['owner'];
            }
        }

        return $groups;
    }

    /**
     * @return list<array{id: mixed, group: string, component: ?string, empty: bool}>
     */
    public function findCandidatePositions(): array
    {
        $entityManager = $this->getEntityManager(ComponentPosition::class);
        $rows = $entityManager->createQueryBuilder()
            ->select('p.id AS id', 'IDENTITY(p.componentGroup) AS grp', 'IDENTITY(p.component) AS component', 'CASE WHEN p.component IS NULL AND p.pageDataProperty IS NULL THEN 1 ELSE 0 END AS empty')
            ->from(ComponentPosition::class, 'p')
            ->innerJoin('p.componentGroup', 'g')
            ->andWhere('(g.pages IS EMPTY AND g.layouts IS EMPTY) OR (p.component IS NULL AND p.pageDataProperty IS NULL)')
            ->getQuery()
            ->getResult();

        return array_map(static fn (array $row) => [
            'id' => $row['id'],
            'group' => (string) $row['grp'],
            'component' => null === $row['component'] ? null : (string) $row['component'],
            'empty' => 1 === (int) $row['empty'],
        ], $rows);
    }

    /**
     * @return array{list<class-string>, array<string, array{id: mixed, type: int, published: ?string}>}
     */
    public function findCandidateComponents(): array
    {
        $entityManager = $this->getEntityManager(AbstractComponent::class);
        $componentClasses = array_values($entityManager->getClassMetadata(AbstractComponent::class)->discriminatorMap);
        usort($componentClasses, static fn (string $a, string $b) => \count(class_parents($b)) <=> \count(class_parents($a)));
        $type = 'CASE';
        foreach ($componentClasses as $index => $componentClass) {
            $type .= \sprintf(' WHEN c INSTANCE OF %s THEN %d', $componentClass, $index);
        }
        $type .= \sprintf(' ELSE %d END', \count($componentClasses) - 1);

        $queryBuilder = $entityManager->createQueryBuilder()
            ->select('c.id AS id', $type . ' AS type')
            ->from(AbstractComponent::class, 'c')
            ->andWhere(\sprintf('c.id NOT IN (SELECT IDENTITY(ap.component) FROM %s ap JOIN ap.componentGroup ag WHERE ap.component IS NOT NULL AND (ag.pages IS NOT EMPTY OR ag.layouts IS NOT EMPTY))', ComponentPosition::class));

        $published = [];
        foreach ($entityManager->getMetadataFactory()->getAllMetadata() as $metadata) {
            if ($metadata->isMappedSuperclass) {
                continue;
            }
            if (is_a($metadata->getName(), AbstractPageData::class, true)) {
                foreach ($this->getOwnComponentAssociations($metadata) as $field) {
                    $this->excludeReferenced($queryBuilder, $metadata->getName(), $field);
                }
            }
            if (is_a($metadata->getName(), AbstractComponent::class, true) && $this->publishableAttributeReader->isConfigured($metadata->getName())) {
                $field = $this->publishableAttributeReader->getConfiguration($metadata->getName())->associationName;
                if ($metadata->hasAssociation($field) && !$metadata->isInheritedAssociation($field)) {
                    $alias = 'published' . \count($published);
                    $published[] = $alias;
                    $queryBuilder->addSelect(\sprintf('(SELECT IDENTITY(d%1$s.%2$s) FROM %3$s d%1$s WHERE d%1$s.id = c.id) AS %1$s', $alias, $field, $metadata->getName()));
                }
            }
        }

        $components = [];
        foreach ($queryBuilder->getQuery()->getResult() as $row) {
            $publishedId = null;
            foreach ($published as $alias) {
                $publishedId ??= $row[$alias];
            }
            $components[(string) $row['id']] = [
                'id' => $row['id'],
                'type' => (int) $row['type'],
                'published' => null === $publishedId ? null : (string) $publishedId,
            ];
        }

        return [$componentClasses, $components];
    }

    /**
     * @return list<string>
     */
    private function getOwnComponentAssociations(ClassMetadata $metadata): array
    {
        $fields = [];
        foreach ($metadata->getAssociationNames() as $field) {
            if (
                $metadata->isAssociationWithSingleJoinColumn($field)
                && !$metadata->isInheritedAssociation($field)
                && is_a($metadata->getAssociationTargetClass($field), AbstractComponent::class, true)
            ) {
                $fields[] = $field;
            }
        }

        return $fields;
    }

    private function excludeReferenced(QueryBuilder $queryBuilder, string $class, string $field): void
    {
        $alias = 'r' . \count($queryBuilder->getDQLPart('where')?->getParts() ?? []);
        $queryBuilder->andWhere(\sprintf('c.id NOT IN (SELECT IDENTITY(%1$s.%2$s) FROM %3$s %1$s WHERE %1$s.%2$s IS NOT NULL)', $alias, $field, $class));
    }
}
