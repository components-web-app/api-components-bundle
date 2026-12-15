<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Helper\OrphanedResource;

use ApiPlatform\Metadata\IriConverterInterface;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Silverback\ApiComponentsBundle\ApiResource\OrphanedResourceReport;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractComponent;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentGroup;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentPosition;
use Silverback\ApiComponentsBundle\Helper\ComponentUsage\ComponentRelations;
use Silverback\ApiComponentsBundle\Repository\Core\OrphanCandidateRepository;
use Silverback\ApiComponentsBundle\Utility\ClassMetadataTrait;

/**
 * @internal
 */
class OrphanedResourceDetector
{
    use ClassMetadataTrait;

    public const string COMPONENT_GROUPS = 'componentGroups';
    public const string COMPONENT_POSITIONS = 'componentPositions';
    public const string COMPONENTS = 'components';

    public function __construct(
        ManagerRegistry $registry,
        private readonly OrphanCandidateRepository $candidates,
        private readonly IriConverterInterface $iriConverter,
        private readonly ComponentRelations $componentRelations,
    ) {
        $this->initRegistry($registry);
    }

    public function detect(): OrphanedResourceReport
    {
        $orphans = $this->findOrphans();

        return new OrphanedResourceReport(
            new \DateTimeImmutable(),
            array_keys($orphans[self::COMPONENT_GROUPS]),
            array_keys($orphans[self::COMPONENT_POSITIONS]),
            array_keys($orphans[self::COMPONENTS]),
        );
    }

    /**
     * @return array{componentGroups: array<string, array{class-string, mixed}>, componentPositions: array<string, array{class-string, mixed}>, components: array<string, array{class-string, mixed}>}
     */
    public function findOrphans(): array
    {
        $entityManager = $this->getEntityManager(AbstractComponent::class);

        $groups = $this->candidates->findUnanchoredGroups();
        $positions = $this->candidates->findCandidatePositions();
        [$componentClasses, $components] = $this->candidates->findCandidateComponents();

        $reaches = [];
        $live = [];
        foreach ($groups as $group => ['owners' => $owners]) {
            foreach ($owners as $owner) {
                if (isset($components[$owner])) {
                    $reaches['c' . $owner][] = 'g' . $group;
                } else {
                    $live['g' . $group] = true;
                }
            }
        }
        foreach ($components as $component => ['published' => $published]) {
            if (null !== $published && isset($components[$published])) {
                $reaches['c' . $published][] = 'c' . $component;
            } elseif (null !== $published) {
                $live['c' . $component] = true;
            }
        }
        foreach ($positions as ['group' => $group, 'component' => $component]) {
            if (null !== $component && isset($components[$component])) {
                $reaches['g' . $group][] = 'c' . $component;
            }
        }
        foreach ($this->componentRelations->findAll() as ['holder' => $holder, 'held' => $held]) {
            if (isset($components[$holder])) {
                $reaches['c' . $holder][] = 'c' . $held;
            } else {
                $live['c' . $held] = true;
            }
        }

        $queue = array_keys($live);
        while (null !== ($node = array_pop($queue))) {
            foreach ($reaches[$node] ?? [] as $reached) {
                if (!isset($live[$reached])) {
                    $live[$reached] = true;
                    $queue[] = $reached;
                }
            }
        }

        $orphanedGroups = [];
        foreach ($groups as $group => ['id' => $id]) {
            if (!isset($live['g' . $group])) {
                $orphanedGroups[] = [ComponentGroup::class, $id];
            }
        }
        $orphanedPositions = [];
        foreach ($positions as ['id' => $id, 'group' => $group, 'empty' => $empty]) {
            if ($empty || (isset($groups[$group]) && !isset($live['g' . $group]))) {
                $orphanedPositions[] = [ComponentPosition::class, $id];
            }
        }
        $orphanedComponents = [];
        foreach ($components as $component => ['id' => $id, 'type' => $type, 'published' => $published]) {
            if (null === $published && !isset($live['c' . $component])) {
                $orphanedComponents[] = [$componentClasses[$type], $id];
            }
        }

        return [
            self::COMPONENT_GROUPS => $this->toSortedReferences($entityManager, $orphanedGroups),
            self::COMPONENT_POSITIONS => $this->toSortedReferences($entityManager, $orphanedPositions),
            self::COMPONENTS => $this->toSortedReferences($entityManager, $orphanedComponents),
        ];
    }

    /**
     * @param array<array{class-string, mixed}> $references
     *
     * @return array<string, array{class-string, mixed}>
     */
    private function toSortedReferences(EntityManagerInterface $entityManager, array $references): array
    {
        $sorted = [];
        foreach ($references as $reference) {
            $sorted[$this->iriConverter->getIriFromResource($entityManager->getReference($reference[0], $reference[1]))] = $reference;
        }
        ksort($sorted, \SORT_STRING);

        return $sorted;
    }
}
