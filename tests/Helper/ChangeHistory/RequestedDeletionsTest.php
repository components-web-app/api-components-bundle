<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Helper\ChangeHistory;

use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Helper\ChangeHistory\RequestedDeletions;

final class RequestedDeletionsTest extends TestCase
{
    public function test_only_a_marked_resource_is_requested_until_a_reset(): void
    {
        $deletions = new RequestedDeletions();
        $marked = new \stdClass();
        $other = new \stdClass();
        $deletions->mark($marked);

        self::assertSame([true, false], [$deletions->isRequested($marked), $deletions->isRequested($other)]);
        $deletions->reset();
        self::assertFalse($deletions->isRequested($marked));
    }
}
