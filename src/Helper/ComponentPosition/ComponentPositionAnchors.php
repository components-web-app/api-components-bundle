<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */


namespace Silverback\ApiComponentsBundle\Helper\ComponentPosition;

use Silverback\ApiComponentsBundle\Entity\Core\ComponentPosition;
use Symfony\Contracts\Service\ResetInterface;

final class ComponentPositionAnchors implements ResetInterface
{
    /**
     * @var \WeakMap<ComponentPosition, array{after: ?string, before: ?string, sortValueSent: bool}>
     */
    private \WeakMap $anchors;

    public function __construct()
    {
        $this->anchors = new \WeakMap();
    }

    public function after(ComponentPosition $position): ?string
    {
        return isset($this->anchors[$position]) ? $this->anchors[$position]['after'] : null;
    }

    public function before(ComponentPosition $position): ?string
    {
        return isset($this->anchors[$position]) ? $this->anchors[$position]['before'] : null;
    }

    public function hasAnchor(ComponentPosition $position): bool
    {
        return null !== $this->after($position) || null !== $this->before($position);
    }

    public function wasSortValueSent(ComponentPosition $position): bool
    {
        return isset($this->anchors[$position]) && $this->anchors[$position]['sortValueSent'];
    }

    public function setAnchors(ComponentPosition $position, ?string $after, ?string $before): void
    {
        $this->anchors[$position] = ['after' => $after, 'before' => $before, 'sortValueSent' => $this->wasSortValueSent($position)];
    }

    public function markSortValueSent(ComponentPosition $position): void
    {
        $this->anchors[$position] = ['after' => $this->after($position), 'before' => $this->before($position), 'sortValueSent' => true];
    }

    public function reset(): void
    {
        $this->anchors = new \WeakMap();
    }
}
