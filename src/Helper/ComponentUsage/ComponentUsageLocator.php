<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Helper\ComponentUsage;

use ApiPlatform\Metadata\IriConverterInterface;
use Doctrine\Persistence\ManagerRegistry;
use Ramsey\Uuid\UuidInterface;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractPageData;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentPosition;
use Silverback\ApiComponentsBundle\Entity\Core\Layout;
use Silverback\ApiComponentsBundle\Entity\Core\Page;
use Silverback\ApiComponentsBundle\Repository\Core\ComponentRelationRepository;
use Silverback\ApiComponentsBundle\Repository\Core\ComponentUsageRepository;
use Silverback\ApiComponentsBundle\Utility\ClassMetadataTrait;

/**
 * @phpstan-import-type Location from ComponentUsageLocations
 * @phpstan-import-type PresentedLocation from ComponentUsageLocations
 * @phpstan-import-type RenderedOn from ComponentUsageLocations
 * @phpstan-import-type LayoutUse from ComponentUsageLocations
 * @phpstan-import-type Walk from ComponentUsageGraph
 * @phpstan-import-type RelationUse from ComponentRelationRepository
 *
 * @phpstan-type Start array{walkUp: \Closure(list<string>): Walk, componentPosition: ?string, pageDataProperty: ?string, component: ?string, property: ?string}
 *
 * @author Daniel West <daniel@silverback.is>
 */
final class ComponentUsageLocator
{
    use ClassMetadataTrait;

    public function __construct(
        ManagerRegistry $registry,
        private readonly ComponentRelationRepository $componentRelations,
        private readonly ComponentUsageRepository $componentUsage,
        private readonly IriConverterInterface $iriConverter,
    ) {
        $this->initRegistry($registry);
    }

    /**
     * @param list<ComponentPosition>                                   $positions
     * @param list<array{pageData: AbstractPageData, property: string}> $pageDataUses
     * @param list<RelationUse>                                         $relationUses
     *
     * @return list<PresentedLocation>
     */
    public function locate(array $positions, array $pageDataUses, array $relationUses = []): array
    {
        $starts = $this->starts([] === $positions && [] === $relationUses ? new ComponentUsageGraph() : $this->loadGraph(), $positions, $relationUses);
        $walks = [];
        $groups = [];
        $components = [];
        $properties = [];
        foreach ($starts as $start) {
            $walk = $start['walkUp']([]);
            $walks[] = $walk;
            array_push($groups, ...$walk['groups']);
            array_push($components, ...$walk['components']);
            array_push($properties, ...$walk['pageDataProperties']);
            if (null !== $start['pageDataProperty']) {
                $properties[] = $start['pageDataProperty'];
            }
        }

        $pagesByGroup = $this->findPagesByGroup($groups);
        $layoutsByGroup = $this->findLayoutsByGroup($groups);
        $templates = [];
        foreach ($pagesByGroup as $pages) {
            foreach ($pages as $page) {
                if ($page['isTemplate']) {
                    $templates[] = $page['id'];
                }
            }
        }
        $pageDataByTemplate = $this->findPageDataByTemplate($templates);
        $pageDataIdsByComponent = $this->componentUsage->findPageDataIdsByComponent($components);

        $detailIds = [];
        foreach ($pageDataIdsByComponent as $ids) {
            array_push($detailIds, ...$ids);
        }
        foreach ($pageDataUses as $use) {
            $detailIds[] = $use['pageData']->getId()->toString();
        }
        $pageDataDetails = $this->findPageData($detailIds);

        $candidates = array_map(static fn (array $details): string => $details['class'], $pageDataDetails);
        foreach ($pageDataByTemplate as $pageData) {
            foreach ($pageData as $details) {
                $candidates[$details['id']] = $details['class'];
            }
        }
        $overrides = [] === $properties ? [] : $this->componentUsage->findOverriddenPageDataProperties($candidates);

        $locations = [];
        foreach ($starts as $index => $start) {
            $walksFor = $this->walksForPageData($start, $walks[$index]);
            $renderedOn = [];
            $layouts = [];
            foreach ($walks[$index]['groups'] as $group) {
                foreach ($pagesByGroup[$group] ?? [] as $page) {
                    $renderedOn[] = $page['renderedOn'];
                    foreach ($pageDataByTemplate[$page['id']] ?? [] as $pageData) {
                        if (\in_array($group, $walksFor($overrides[$pageData['id']] ?? [])['groups'], true)) {
                            $renderedOn[] = $pageData['renderedOn'];
                        }
                    }
                }
                array_push($layouts, ...$layoutsByGroup[$group] ?? []);
            }
            foreach ($walks[$index]['components'] as $component) {
                foreach ($pageDataIdsByComponent[$component] ?? [] as $pageDataId) {
                    if (\in_array($component, $walksFor($overrides[$pageDataId] ?? [])['components'], true)) {
                        $renderedOn[] = $pageDataDetails[$pageDataId]['renderedOn'];
                    }
                }
            }
            usort($layouts, static fn (array $a, array $b): int => strcmp($a['reference'], $b['reference']) ?: strcmp($a['iri'], $b['iri']));

            $locations[] = [
                'componentPosition' => $start['componentPosition'],
                'pageDataProperty' => $start['pageDataProperty'],
                'pageData' => null,
                'component' => $start['component'],
                'property' => $start['property'],
                'layout' => $layouts[0] ?? null,
                'renderedOn' => $renderedOn,
            ];
        }

        foreach ($pageDataUses as $use) {
            $locations[] = [
                'componentPosition' => null,
                'pageDataProperty' => null,
                'pageData' => $this->iriConverter->getIriFromResource($use['pageData']),
                'component' => null,
                'property' => $use['property'],
                'layout' => null,
                'renderedOn' => [$pageDataDetails[$use['pageData']->getId()->toString()]['renderedOn']],
            ];
        }

        return ComponentUsageLocations::present($locations);
    }

    /**
     * @param list<ComponentPosition> $positions
     * @param list<RelationUse>       $relationUses
     *
     * @return list<Start>
     */
    private function starts(ComponentUsageGraph $graph, array $positions, array $relationUses): array
    {
        $starts = [];
        foreach ($positions as $position) {
            $group = $position->componentGroup->getId()->toString();
            $starts[] = [
                'walkUp' => static fn (array $overridden): array => $graph->walkUpFrom($group, $overridden),
                'componentPosition' => $this->iriConverter->getIriFromResource($position),
                'pageDataProperty' => $position->pageDataProperty,
                'component' => null,
                'property' => null,
            ];
        }
        foreach ($relationUses as $use) {
            $starts[] = [
                'walkUp' => static fn (array $overridden): array => $graph->walkUpFromRelation($use['holder']->toString(), $use['held'], $overridden),
                'componentPosition' => null,
                'pageDataProperty' => null,
                'component' => $this->iri($use['class'], $use['holder']),
                'property' => $use['property'],
            ];
        }

        return $starts;
    }

    /**
     * @param Start $start
     * @param Walk  $walk
     *
     * @return \Closure(list<string>): Walk
     */
    private function walksForPageData(array $start, array $walk): \Closure
    {
        $memo = ['' => $walk];

        return static function (array $overridden) use (&$memo, $start): array {
            if (\in_array($start['pageDataProperty'], $overridden, true)) {
                return ['groups' => [], 'components' => [], 'pageDataProperties' => []];
            }

            return $memo[implode(' ', $overridden)] ??= $start['walkUp']($overridden);
        };
    }

    private function loadGraph(): ComponentUsageGraph
    {
        $ownersByGroup = [];
        $publishedByComponent = [];
        foreach ($this->componentUsage->findGroupOwners() as $row) {
            $ownersByGroup[$row['group']][] = $row['owner'];
            if (null !== $row['published']) {
                $publishedByComponent[$row['owner']] = $row['published'];
            }
        }

        $holdersByComponent = [];
        foreach ($this->componentUsage->findPositionsHoldingGroupOwnersOrRelationHolders() as $row) {
            $holdersByComponent[$row['component']][] = ['group' => $row['group'], 'pageDataProperty' => $row['pageDataProperty']];
        }

        $relationHoldersByComponent = [];
        foreach ($this->componentRelations->findAll() as $relation) {
            $relationHoldersByComponent[$relation['held']][] = $relation['holder'];
            if (null !== $relation['publishedHolder']) {
                $publishedByComponent[$relation['holder']] = $relation['publishedHolder'];
            }
        }

        return new ComponentUsageGraph($ownersByGroup, $publishedByComponent, $holdersByComponent, $relationHoldersByComponent);
    }

    /**
     * @param list<string> $groups
     *
     * @return array<string, list<array{id: string, isTemplate: bool, renderedOn: RenderedOn}>>
     */
    private function findPagesByGroup(array $groups): array
    {
        $pagesByGroup = [];
        foreach ($this->componentUsage->findPagesOwningGroups($groups) as $row) {
            $pagesByGroup[$row['group']][] = [
                'id' => $row['id']->toString(),
                'isTemplate' => $row['isTemplate'],
                'renderedOn' => $this->renderedOn(Page::class, $row),
            ];
        }

        return $pagesByGroup;
    }

    /**
     * @param list<string> $groups
     *
     * @return array<string, list<LayoutUse>>
     */
    private function findLayoutsByGroup(array $groups): array
    {
        $layoutsByGroup = [];
        foreach ($this->componentUsage->findLayoutsOwningGroups($groups) as $row) {
            $layoutsByGroup[$row['group']][] = [
                'iri' => $this->iri(Layout::class, $row['id']),
                'reference' => $row['reference'],
            ];
        }

        return $layoutsByGroup;
    }

    /**
     * @param list<string> $templates
     *
     * @return array<string, list<array{id: string, class: class-string, renderedOn: RenderedOn}>>
     */
    private function findPageDataByTemplate(array $templates): array
    {
        $byTemplate = [];
        foreach ($this->componentUsage->findPageDataUsingTemplates($templates) as $row) {
            $byTemplate[$row['key']][] = ['id' => $row['id']->toString(), 'class' => $row['class'], 'renderedOn' => $this->renderedOn($row['class'], $row)];
        }

        return $byTemplate;
    }

    /**
     * @param list<string> $ids
     *
     * @return array<string, array{class: class-string, renderedOn: RenderedOn}>
     */
    private function findPageData(array $ids): array
    {
        $byId = [];
        foreach ($this->componentUsage->findPageDataByIds($ids) as $row) {
            $byId[$row['id']->toString()] = ['class' => $row['class'], 'renderedOn' => $this->renderedOn($row['class'], $row)];
        }

        return $byId;
    }

    /**
     * @param class-string                                                 $class
     * @param array{id: UuidInterface, title: ?string, routePath: ?string} $row
     *
     * @return RenderedOn
     */
    private function renderedOn(string $class, array $row): array
    {
        return [
            'iri' => $this->iri($class, $row['id']),
            'title' => $row['title'],
            'routePath' => $row['routePath'],
        ];
    }

    /**
     * @param class-string $class
     */
    private function iri(string $class, UuidInterface $id): string
    {
        return (string) $this->iriConverter->getIriFromResource($this->getEntityManager($class)->getReference($class, $id));
    }
}
