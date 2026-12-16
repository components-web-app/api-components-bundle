<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Mercure;

use Cwa\ApiBundle\Mercure\DraftTopic;
use PHPUnit\Framework\TestCase;

class DraftTopicTest extends TestCase
{
    public function test_the_draft_query_is_added_once(): void
    {
        self::assertSame('/pages/1?draft=1', DraftTopic::with('/pages/1'));
        self::assertSame(['/pages/1?draft=1', '/pages/2?draft=1'], DraftTopic::with(['/pages/1', '/pages/2?draft=1']));
    }

    public function test_the_draft_query_is_removed(): void
    {
        self::assertSame('/pages/1', DraftTopic::without('/pages/1?draft=1'));
        self::assertSame(['/pages/1', '/pages/2'], DraftTopic::without(['/pages/1', '/pages/2?draft=1']));
    }
}
