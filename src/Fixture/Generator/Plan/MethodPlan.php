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

/**
 * @internal
 */
final class MethodPlan
{
    /** @var list<string> */
    public private(set) array $arguments = [];

    /** @var list<string> */
    public private(set) array $calls = [];

    /** @var list<GroupPlan> */
    public private(set) array $groups = [];

    /** @var list<MethodPlan> */
    public private(set) array $children = [];

    /** @var list<ComponentPlan> */
    public private(set) array $components = [];

    /** @var list<Assignment> */
    public private(set) array $lateAssignments = [];

    public private(set) ?string $entityClass = null;

    /** @var list<Assignment> */
    public private(set) array $entityAssignments = [];

    /** @var list<list<string>> */
    public private(set) array $redirects = [];

    public function __construct(
        public readonly MethodKind $kind,
        public readonly string $name,
        public readonly ?object $entity = null,
    ) {
    }

    public function addArguments(string ...$arguments): void
    {
        array_push($this->arguments, ...$arguments);
    }

    public function addCalls(string ...$calls): void
    {
        array_push($this->calls, ...$calls);
    }

    public function addGroup(GroupPlan ...$groups): void
    {
        array_push($this->groups, ...$groups);
    }

    public function addChild(self ...$children): void
    {
        array_push($this->children, ...$children);
    }

    public function declare(ComponentPlan ...$components): void
    {
        array_push($this->components, ...$components);
    }

    public function addLateAssignment(Assignment ...$lateAssignments): void
    {
        array_push($this->lateAssignments, ...$lateAssignments);
    }

    public function buildEntity(string $class): void
    {
        $this->entityClass = $class;
    }

    public function addEntityAssignment(Assignment ...$entityAssignments): void
    {
        array_push($this->entityAssignments, ...$entityAssignments);
    }

    /**
     * @param list<string> ...$redirects
     */
    public function addRedirect(array ...$redirects): void
    {
        array_push($this->redirects, ...$redirects);
    }
}
