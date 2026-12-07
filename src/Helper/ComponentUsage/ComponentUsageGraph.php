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

/**
 * @phpstan-type Holder array{group: string, pageDataProperty: ?string}
 * @phpstan-type Walk array{groups: list<string>, components: list<string>, pageDataProperties: list<string>}
 *
 * @author Daniel West <daniel@silverback.is>
 */
final readonly class ComponentUsageGraph
{
    /**
     * @param array<string, list<string>> $ownersByGroup
     * @param array<string, string>       $publishedByComponent
     * @param array<string, list<Holder>> $holdersByComponent
     * @param array<string, list<string>> $relationHoldersByComponent
     */
    public function __construct(
        private array $ownersByGroup = [],
        private array $publishedByComponent = [],
        private array $holdersByComponent = [],
        private array $relationHoldersByComponent = [],
    ) {
    }

    /**
     * @param list<string> $overriddenProperties
     *
     * @return Walk
     */
    public function walkUpFrom(string $group, array $overriddenProperties = []): array
    {
        return $this->walk([$group], [], $overriddenProperties, null);
    }

    /**
     * @param list<string> $overriddenProperties
     *
     * @return Walk
     */
    public function walkUpFromRelation(string $holder, string $held, array $overriddenProperties = []): array
    {
        return $this->walk([], [$holder], $overriddenProperties, $held);
    }

    /**
     * @param list<string> $groupQueue
     * @param list<string> $componentQueue
     * @param list<string> $overriddenProperties
     *
     * @return Walk
     */
    private function walk(array $groupQueue, array $componentQueue, array $overriddenProperties, ?string $held): array
    {
        $groups = [];
        $components = [];
        $properties = [];

        while ([] !== $groupQueue || [] !== $componentQueue) {
            while (null !== ($component = array_shift($componentQueue))) {
                foreach ($this->family($component) as $member) {
                    if ($member === $held || isset($components[$member])) {
                        continue;
                    }
                    $components[$member] = $member;
                    array_push($componentQueue, ...$this->relationHoldersByComponent[$member] ?? []);
                    foreach ($this->holdersByComponent[$member] ?? [] as $holder) {
                        $property = $holder['pageDataProperty'];
                        if (null !== $property) {
                            $properties[$property] = $property;
                            if (\in_array($property, $overriddenProperties, true)) {
                                continue;
                            }
                        }
                        $groupQueue[] = $holder['group'];
                    }
                }
            }

            $group = array_shift($groupQueue);
            if (null !== $group && !isset($groups[$group])) {
                $groups[$group] = $group;
                $componentQueue = $this->ownersByGroup[$group] ?? [];
            }
        }

        return ['groups' => array_values($groups), 'components' => array_values($components), 'pageDataProperties' => array_values($properties)];
    }

    /**
     * @return list<string>
     */
    private function family(string $component): array
    {
        $published = $this->publishedByComponent[$component] ?? null;

        return null === $published ? [$component] : [$component, $published];
    }
}
