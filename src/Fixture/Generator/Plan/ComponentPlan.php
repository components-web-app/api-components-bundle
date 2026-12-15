<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Fixture\Generator\Plan;

use Silverback\ApiComponentsBundle\Entity\Core\AbstractComponent;

/**
 * @internal
 */
final class ComponentPlan
{
    public private(set) string $name = '';
    public private(set) bool $property = false;
    public private(set) bool $inline = false;
    public private(set) ?ComponentPlan $draft = null;

    /** @var list<string> */
    public private(set) array $phrases = [];

    /** @var list<Assignment> */
    public private(set) array $assignments = [];

    public private(set) bool $publishNow = false;

    public private(set) ?string $publishAt = null;

    /** @var list<string> */
    public private(set) array $links = [];

    /** @var list<GroupPlan> */
    public private(set) array $groups = [];

    public private(set) int $uses = 0;

    /** @var array<int, MethodPlan> */
    public private(set) array $scopes = [];

    public private(set) bool $related = false;

    public function __construct(
        public readonly AbstractComponent $component,
        public readonly string $class,
        public private(set) MethodPlan $scope,
        public readonly ?self $published = null,
    ) {
        $this->scopes[spl_object_id($scope)] = $scope;
    }

    public function nameAs(string $name): void
    {
        $this->name = $name;
    }

    public function makeProperty(): void
    {
        $this->property = true;
    }

    public function decideInline(): void
    {
        $this->inline = $this->canBeInline();
    }

    public function attachDraft(self $draft): void
    {
        $this->draft = $draft;
    }

    /**
     * @param list<string> $phrases
     */
    public function describeAs(array $phrases): void
    {
        $this->phrases = $phrases;
    }

    public function addAssignment(Assignment ...$assignments): void
    {
        array_push($this->assignments, ...$assignments);
    }

    public function markPublishedNow(): void
    {
        $this->publishNow = true;
    }

    public function scheduleAt(string $publishAt): void
    {
        $this->publishAt = $publishAt;
    }

    public function addLinks(string ...$links): void
    {
        array_push($this->links, ...$links);
    }

    public function addGroup(GroupPlan ...$groups): void
    {
        array_push($this->groups, ...$groups);
    }

    public function useIn(MethodPlan $method): void
    {
        ++$this->uses;
        $this->scopes[spl_object_id($method)] = $method;
    }

    public function leave(MethodPlan $method): void
    {
        unset($this->scopes[spl_object_id($method)]);
    }

    public function markRelated(): void
    {
        $this->related = true;
    }

    public function moveTo(MethodPlan $method): void
    {
        $this->scope = $method;
        $this->scopes[spl_object_id($method)] = $method;
    }

    public function declareIn(MethodPlan $method): void
    {
        $this->scope = $method;
    }

    public function canBeInline(): bool
    {
        return !$this->property
            && 1 === $this->uses
            && !$this->related
            && null === $this->published
            && null === $this->draft
            && [] === $this->assignments
            && [] === $this->links
            && [] === $this->groups
            && null === $this->publishAt;
    }

    public function isUnplacedDraft(): bool
    {
        return null !== $this->published && 0 === $this->uses;
    }
}
