<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Helper\ComponentBin;

use ApiPlatform\Metadata\IriConverterInterface;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use Cwa\ApiBundle\Entity\Core\AbstractComponent;
use Cwa\ApiBundle\Entity\Core\ComponentPosition;
use Cwa\ApiBundle\Helper\ChangeHistory\ChangeAuthors;
use Cwa\ApiBundle\Helper\ChangeHistory\ChangeHistoryRecorder;
use Cwa\ApiBundle\Helper\ChangeHistory\Snapshots;
use Cwa\ApiBundle\Helper\ComponentUsage\ComponentRelations;
use Cwa\ApiBundle\Helper\ComponentUsage\ComponentUsageLocations;
use Cwa\ApiBundle\Helper\ComponentUsage\ComponentUsageLocator;
use Cwa\ApiBundle\Helper\Publishable\PublishableStatusChecker;
use Cwa\ApiBundle\Repository\Core\ComponentPositionRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @phpstan-import-type RenderedOn from ComponentUsageLocations
 * @phpstan-import-type LayoutUse from ComponentUsageLocations
 *
 * @phpstan-type BinRow array{id: mixed, deletedAt: \DateTimeImmutable, deletedFrom: ?string, component: ?string, class: class-string}
 * @phpstan-type BinEntry array{position: ?string, component: ?string, componentType: ?string, label: ?string, deletedBy: array{'@id': ?string, username: ?string}|null, deletedAt: string, removedAt: string, originalPlaceExists: bool, layout: ?LayoutUse, renderedOn: list<RenderedOn>, renderedOnCount: int}
 */
final readonly class BinReader
{
    public const int PER_PAGE = 30;

    public function __construct(
        private ManagerRegistry $registry,
        private ComponentPositionRepository $repository,
        private IriConverterInterface $iriConverter,
        private ResourceMetadataCollectionFactoryInterface $resourceMetadataFactory,
        private ComponentRelations $componentRelations,
        private ComponentUsageLocator $usageLocator,
        private Snapshots $snapshots,
        private PublishableStatusChecker $publishableStatusChecker,
        private BinRetention $retention,
        private ?ChangeAuthors $authors = null,
    ) {
    }

    /**
     * @return array{totalItems: int, entries: list<BinEntry>}
     */
    public function list(int $page): array
    {
        $entityManager = $this->entityManager();
        $rows = $this->rows($entityManager, $page);
        $labels = $this->labels($entityManager, $rows);
        $iris = array_map(fn (array $row): ?string => $this->iriConverter->getIriFromResource($entityManager->getReference(ComponentPosition::class, $row['id'])), $rows);
        $authors = $this->authors?->latest(ChangeHistoryRecorder::BIN, array_values(array_filter($iris))) ?? [];
        $groups = [];
        foreach ($rows as $index => $row) {
            if (null !== $row['deletedFrom']) {
                $groups[(string) $iris[$index]] = $row['deletedFrom'];
            }
        }
        $places = $this->usageLocator->locateGroups($groups);

        $entries = [];
        foreach ($rows as $index => $row) {
            $component = $row['component'];
            $entries[] = [
                'position' => $iris[$index],
                'component' => null === $component ? null : $this->iriConverter->getIriFromResource($entityManager->getReference($row['class'], $component)),
                'componentType' => null === $component ? null : ($this->resourceMetadataFactory->create($row['class'])[0] ?? null)?->getShortName(),
                'label' => $labels[(string) $component] ?? null,
                'deletedBy' => $authors[(string) $iris[$index]] ?? null,
                'deletedAt' => $row['deletedAt']->format(\DATE_ATOM),
                'removedAt' => $this->retention->removedAt($row['deletedAt'])->format(\DATE_ATOM),
                'originalPlaceExists' => null !== $row['deletedFrom'],
                ...$places[(string) $iris[$index]] ?? ['layout' => null, 'renderedOn' => [], 'renderedOnCount' => 0],
            ];
        }

        return ['totalItems' => $this->repository->countBinned(), 'entries' => $entries];
    }

    /**
     * @return list<BinRow>
     */
    private function rows(EntityManagerInterface $entityManager, int $page): array
    {
        $queryBuilder = $entityManager->createQueryBuilder()
            ->select('position.id AS id', 'position.deletedAt AS deletedAt', 'IDENTITY(position.deletedFrom) AS deletedFrom', 'component.id AS componentId')
            ->from(ComponentPosition::class, 'position')
            ->leftJoin('position.component', 'component')
            ->where('position.deletedAt IS NOT NULL')
            ->orderBy('position.deletedAt', 'DESC')
            ->addOrderBy('position.id', 'DESC')
            ->setFirstResult(($page - 1) * self::PER_PAGE)
            ->setMaxResults(self::PER_PAGE);
        $classes = $this->componentRelations->selectClass($queryBuilder, 'component', AbstractComponent::class);

        $rows = [];
        foreach ($queryBuilder->getQuery()->getResult() as $row) {
            $rows[] = [
                'id' => $row['id'],
                'deletedAt' => new \DateTimeImmutable($row['deletedAt']->format('Y-m-d H:i:s'), new \DateTimeZone('UTC')),
                'deletedFrom' => null === $row['deletedFrom'] ? null : (string) $row['deletedFrom'],
                'component' => $row['componentId'],
                'class' => $classes[$row['type']],
            ];
        }

        return $rows;
    }

    /**
     * @param list<BinRow> $rows
     *
     * @return array<string, string>
     */
    private function labels(EntityManagerInterface $entityManager, array $rows): array
    {
        $ids = [];
        foreach ($rows as $row) {
            if (null !== $row['component']) {
                $ids[$row['class']][] = (string) $row['component'];
            }
        }

        $labels = [];
        foreach ($ids as $class => $componentIds) {
            $fields = $this->publishableStatusChecker->isGranted($class) ? $this->snapshots->labelFields($class) : [];
            if ([] === $fields) {
                continue;
            }
            $components = $entityManager->createQueryBuilder()
                ->select('component.id AS id')
                ->from($class, 'component')
                ->where('component.id IN (:ids)')
                ->setParameter('ids', array_values(array_unique($componentIds)), ArrayParameterType::STRING);
            foreach ($fields as $index => $field) {
                $components->addSelect(\sprintf('component.%s AS label%d', $field, $index));
            }
            foreach ($components->getQuery()->getResult() as $component) {
                $label = Snapshots::firstLabel(array_combine($fields, array_map(static fn (int $index): mixed => $component['label' . $index], array_keys($fields))));
                if (null !== $label) {
                    $labels[(string) $component['id']] = $label;
                }
            }
        }

        return $labels;
    }

    private function entityManager(): EntityManagerInterface
    {
        $entityManager = $this->registry->getManagerForClass(ComponentPosition::class);
        \assert($entityManager instanceof EntityManagerInterface);

        return $entityManager;
    }
}
