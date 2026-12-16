<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Fixture\Load;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ObjectManager;
use Silverback\ApiComponentsBundle\Entity\Core\Layout;
use Silverback\ApiComponentsBundle\Entity\Core\Page;
use Silverback\ApiComponentsBundle\Entity\Core\Route;
use Silverback\ApiComponentsBundle\Fixture\Builder\GroupBuilder;
use Silverback\ApiComponentsBundle\Fixture\Builder\LayoutBuilder;
use Silverback\ApiComponentsBundle\Fixture\Builder\PageBuilder;
use Silverback\ApiComponentsBundle\Fixture\CwaFixtureSummary;
use Silverback\ApiComponentsBundle\Helper\Route\RouteGeneratorInterface;

/**
 * @internal
 */
final class ExistingContentResolver
{
    /** @var array<int, string> keyed by spl_object_id of the LayoutBuilder, PageBuilder or PageDataBuilder */
    private array $decisions = [];

    /** @var array<int, object> keyed by spl_object_id of the scaffold entity */
    private array $resolved = [];

    /** @var array<int, true> keyed by spl_object_id of entities that were already in the database */
    private array $existing = [];

    /** @var array<int, true> keyed by spl_object_id of scaffold objects that must never be persisted */
    private array $skipped = [];

    /** @var array<int, GroupBuilder> */
    private array $skippedGroupBuilders = [];

    /** @var array<int, true> */
    private array $persisted = [];

    /**
     * @param \Closure(object): array<GroupBuilder> $groupBuildersOf
     */
    public function __construct(
        private readonly ?ObjectManager $manager,
        private readonly FixtureLoadLog $log,
        private readonly RouteGeneratorInterface $routeGenerator,
        private readonly \Closure $groupBuildersOf,
    ) {
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T|null
     */
    public function findOne(string $class, array $criteria): ?object
    {
        return $this->manager->getRepository($class)->findOneBy($criteria);
    }

    public function decisionOf(object $builder): ?string
    {
        return $this->decisions[spl_object_id($builder)] ?? null;
    }

    public function isCreated(object $builder): bool
    {
        return CwaFixtureSummary::CREATED === $this->decisionOf($builder);
    }

    public function decideLayout(LayoutBuilder $builder, string $ref): void
    {
        if (null === $this->decisionOf($builder)) {
            $this->decide($builder, $builder->getLayout(), $this->findOne(Layout::class, ['reference' => $ref]), CwaFixtureSummary::LAYOUT, $ref);
        }
    }

    public function decidePage(string $ref, PageSpec $spec): void
    {
        $builder = $spec->builder;
        if (null !== $this->decisionOf($builder)) {
            return;
        }
        $existing = $this->findOne(Page::class, ['reference' => $ref]);
        $this->decide($builder, $builder->getPage(), $existing, CwaFixtureSummary::PAGE, $ref);
        if ($existing instanceof Page) {
            $builder->setExistingPage($existing);
        }
    }

    public function decidePageData(PageDataSpec $spec, ?PageBuilder $template): void
    {
        $builder = $spec->builder;
        if (null !== $this->decisionOf($builder)) {
            return;
        }
        $pageData = $builder->getPageData();
        $label = $pageData->getTitle() ?? $pageData::class;

        if ($this->reachesSkipped($pageData)) {
            $this->skip($builder, $pageData, $label, 'parent skipped');

            return;
        }

        if (($builder->isWithoutRoute() || null === $pageData->getTitle()) && null === $spec->route) {
            $parent = $pageData->getParentPage() ?? $pageData->getParentPageData();
            if ((null !== $template && $this->isCreated($template))
                || (null !== $parent && $this->isCreatedInThisRun($parent))) {
                $this->decide($builder, $pageData, null, CwaFixtureSummary::PAGE_DATA, $label);

                return;
            }
            $this->skip($builder, $pageData, $label, 'unidentifiable');

            return;
        }

        $parent = $pageData->getParentPage() ?? $pageData->getParentPageData();
        if (null === $spec->route && null !== $parent && (null === $parent->getRoute() || $this->isCreatedInThisRun($parent))) {
            $this->decide($builder, $pageData, null, CwaFixtureSummary::PAGE_DATA, $label);

            return;
        }

        $path = $spec->route ?? $this->routeGenerator->generatePath($pageData);
        $existing = null === $path ? null : $this->findOne(Route::class, ['path' => $path])?->getPageData();
        if (!$existing instanceof $pageData) {
            $existing = null;
        }
        $this->decide($builder, $pageData, $existing, CwaFixtureSummary::PAGE_DATA, $label);
        if (null !== $existing) {
            $builder->setExistingPageData($existing);
        }
    }

    /**
     * @template T of object
     *
     * @param T $entity
     *
     * @return T
     */
    public function resolve(object $entity): object
    {
        return $this->resolved[spl_object_id($entity)] ?? $entity;
    }

    public function markExisting(object $entity): void
    {
        $this->existing[spl_object_id($entity)] = true;
    }

    public function isExisting(object $entity): bool
    {
        return isset($this->existing[spl_object_id($entity)]);
    }

    public function markPersisted(object $entity): void
    {
        $this->persisted[spl_object_id($entity)] = true;
    }

    public function isPersisted(object $entity): bool
    {
        return isset($this->persisted[spl_object_id($entity)]);
    }

    public function persistedCount(): int
    {
        return \count($this->persisted);
    }

    public function isCreatedInThisRun(object $entity): bool
    {
        return $this->isPersisted($entity) && !$this->isExisting($entity);
    }

    public function isSettled(object $entity): bool
    {
        return $this->isPersisted($entity) || $this->isExisting($entity) || $this->manager->contains($entity);
    }

    public function isScheduledForInsert(object $entity): bool
    {
        return $this->manager instanceof EntityManagerInterface && $this->manager->getUnitOfWork()->isScheduledForInsert($entity);
    }

    public function isSkipped(object $entity): bool
    {
        return isset($this->skipped[spl_object_id($entity)]);
    }

    public function skipGroupBuilder(GroupBuilder $groupBuilder): void
    {
        $this->skippedGroupBuilders[spl_object_id($groupBuilder)] = $groupBuilder;
        $this->syncSkipped();
    }

    public function isGroupBuilderSkipped(GroupBuilder $groupBuilder): bool
    {
        return isset($this->skippedGroupBuilders[spl_object_id($groupBuilder)]);
    }

    public function reachesSkipped(object $entity): bool
    {
        $this->syncSkipped();
        $visited = [];

        return $this->walkForSkipped($entity, $visited);
    }

    public function markSkipped(object $entity): void
    {
        $this->skipped[spl_object_id($entity)] = true;
        foreach (($this->groupBuildersOf)($entity) as $groupBuilder) {
            $this->skippedGroupBuilders[spl_object_id($groupBuilder)] = $groupBuilder;
        }
        $this->syncSkipped();
    }

    public function syncSkipped(): void
    {
        do {
            $changed = false;
            foreach ($this->skippedGroupBuilders as $groupBuilder) {
                foreach ($groupBuilder->getComponents() as $item) {
                    $oid = spl_object_id($item['component']);
                    if (isset($this->skipped[$oid])) {
                        continue;
                    }
                    $this->skipped[$oid] = true;
                    foreach (($this->groupBuildersOf)($item['component']) as $owned) {
                        $this->skippedGroupBuilders[spl_object_id($owned)] = $owned;
                    }
                    $changed = true;
                }
            }
        } while ($changed);
    }

    /**
     * @return list<object>
     */
    public function owningRelations(object $entity): array
    {
        $related = [];
        try {
            $metadata = $this->manager->getClassMetadata($entity::class);
            foreach ($metadata->getAssociationNames() as $assocName) {
                if ($metadata->isAssociationInverseSide($assocName)) {
                    continue;
                }
                $value = $this->readProperty($entity, $assocName);
                if (null === $value) {
                    continue;
                }
                if (is_iterable($value)) {
                    foreach ($value as $item) {
                        if (\is_object($item)) {
                            $related[] = $item;
                        }
                    }
                } elseif (\is_object($value)) {
                    $related[] = $value;
                }
            }
        } catch (\Exception) {
        }

        return $related;
    }

    private function decide(object $builder, object $scaffold, ?object $existing, string $type, string $label): void
    {
        if (null === $existing) {
            $this->decisions[spl_object_id($builder)] = CwaFixtureSummary::CREATED;
            $this->log->note(CwaFixtureSummary::CREATED, $type, $label);

            return;
        }
        $this->decisions[spl_object_id($builder)] = CwaFixtureSummary::KEPT;
        $this->resolved[spl_object_id($scaffold)] = $existing;
        $this->existing[spl_object_id($existing)] = true;
        $this->skipGraph($scaffold);
        $this->log->note(CwaFixtureSummary::KEPT, $type, $label);
    }

    private function skip(object $builder, object $scaffold, string $label, string $reason): void
    {
        $this->decisions[spl_object_id($builder)] = CwaFixtureSummary::SKIPPED;
        $this->skipGraph($scaffold);
        $this->log->note(CwaFixtureSummary::SKIPPED, CwaFixtureSummary::PAGE_DATA, $label, $reason);
    }

    /**
     * @param array<int, true> $visited
     */
    private function walkForSkipped(object $entity, array &$visited): bool
    {
        $oid = spl_object_id($entity);
        if (isset($this->skipped[$oid])) {
            return true;
        }
        if (isset($visited[$oid]) || $this->isSettled($entity)) {
            return false;
        }
        $visited[$oid] = true;
        foreach ($this->owningRelations($entity) as $related) {
            if ($this->walkForSkipped($related, $visited)) {
                return true;
            }
        }

        return false;
    }

    private function skipGraph(object $entity): void
    {
        if ($this->isSkipped($entity)) {
            return;
        }
        $this->markSkipped($entity);
        foreach ($this->owningRelations($entity) as $related) {
            if (!$this->isSettled($related)) {
                $this->skipGraph($related);
            }
        }
    }

    private function readProperty(object $entity, string $property): mixed
    {
        $class = new \ReflectionClass($entity);
        do {
            if ($class->hasProperty($property)) {
                $prop = $class->getProperty($property);

                return $prop->isInitialized($entity) ? $prop->getValue($entity) : null;
            }
        } while ($class = $class->getParentClass());

        return null;
    }
}
