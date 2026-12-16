<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Fixture\Builder;

use Silverback\ApiComponentsBundle\Entity\Core\AbstractComponent;

final class GroupBuilder
{
    private array $components = [];
    private array $pageDataPositions = [];
    private int $nextSort = 0;
    private int $processedComponentCount = 0;
    private int $processedPositionCount = 0;

    public function __construct(
        private readonly string $name,
        private readonly array $allowedClasses = [],
        private readonly ?string $locationReference = null,
        private readonly ?int $maxComponents = null,
        private readonly array $allowedComponentUi = [],
    ) {
    }

    public function add(AbstractComponent $component, ?int $sort = null): self
    {
        $this->components[] = ['component' => $component, 'sort' => $sort ?? $this->nextSort];
        ++$this->nextSort;

        return $this;
    }

    public function pageDataPosition(string $pageDataClass, string $propertyName, ?int $sort = null): self
    {
        $this->pageDataPositions[] = ['class' => $pageDataClass, 'property' => $propertyName, 'sort' => $sort ?? $this->nextSort];
        ++$this->nextSort;

        return $this;
    }

    /**
     * @internal
     */
    public function getName(): string
    {
        return $this->name;
    }

    /**
     * @internal
     */
    public function getAllowedClasses(): array
    {
        return $this->allowedClasses;
    }

    /**
     * @internal
     */
    public function getMaxComponents(): ?int
    {
        return $this->maxComponents;
    }

    /**
     * @internal
     *
     * @return array<class-string, array{ui?: list<string|null>, styles?: list<string>}>
     */
    public function getAllowedComponentUi(): array
    {
        return $this->allowedComponentUi;
    }

    /**
     * @internal
     */
    public function getLocationReference(): ?string
    {
        return $this->locationReference;
    }

    /**
     * @internal
     */
    public function getComponents(): array
    {
        return $this->components;
    }

    /**
     * @internal
     */
    public function getPageDataPositions(): array
    {
        return $this->pageDataPositions;
    }

    /**
     * @internal
     */
    public function getNewComponents(): array
    {
        $new = \array_slice($this->components, $this->processedComponentCount);
        $this->processedComponentCount = \count($this->components);

        return $new;
    }

    /**
     * @internal
     */
    public function getNewPageDataPositions(): array
    {
        $new = \array_slice($this->pageDataPositions, $this->processedPositionCount);
        $this->processedPositionCount = \count($this->pageDataPositions);

        return $new;
    }
}
