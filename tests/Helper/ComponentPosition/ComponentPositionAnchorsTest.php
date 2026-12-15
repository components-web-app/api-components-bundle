<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */


namespace Silverback\ApiComponentsBundle\Tests\Helper\ComponentPosition;

use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentPosition;
use Silverback\ApiComponentsBundle\Helper\ComponentPosition\ComponentPositionAnchors;

class ComponentPositionAnchorsTest extends TestCase
{
    public function test_a_position_nothing_was_recorded_for_has_no_anchor_and_no_sort_value(): void
    {
        $anchors = new ComponentPositionAnchors();
        $position = new ComponentPosition();

        self::assertSame([null, null, false, false], [$anchors->after($position), $anchors->before($position), $anchors->hasAnchor($position), $anchors->wasSortValueSent($position)]);
    }

    public function test_anchors_and_a_sent_sort_value_are_kept_per_position_and_neither_replaces_the_other(): void
    {
        $anchors = new ComponentPositionAnchors();
        $position = new ComponentPosition();
        $other = new ComponentPosition();

        $anchors->setAnchors($position, '/a', null);
        $anchors->markSortValueSent($position);
        self::assertSame(['/a', null, true, true], [$anchors->after($position), $anchors->before($position), $anchors->hasAnchor($position), $anchors->wasSortValueSent($position)]);

        $anchors->setAnchors($position, null, '/b');
        self::assertSame([null, '/b', true, true], [$anchors->after($position), $anchors->before($position), $anchors->hasAnchor($position), $anchors->wasSortValueSent($position)]);
        self::assertSame([null, null, false, false], [$anchors->after($other), $anchors->before($other), $anchors->hasAnchor($other), $anchors->wasSortValueSent($other)]);
    }

    public function test_null_anchors_are_no_anchor(): void
    {
        $anchors = new ComponentPositionAnchors();
        $position = new ComponentPosition();
        $anchors->setAnchors($position, null, null);

        self::assertFalse($anchors->hasAnchor($position));
    }

    public function test_a_reset_forgets_every_position(): void
    {
        $anchors = new ComponentPositionAnchors();
        $position = new ComponentPosition();
        $anchors->setAnchors($position, '/a', '/b');
        $anchors->markSortValueSent($position);

        $anchors->reset();

        self::assertSame([null, null, false], [$anchors->after($position), $anchors->before($position), $anchors->wasSortValueSent($position)]);
    }
}
