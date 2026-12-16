<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Functional\Fixture;

use Cwa\ApiBundle\Tests\Functional\FunctionalTestCase;
use Cwa\ApiBundle\Tests\Functional\MockClientCallback;
use Cwa\ApiBundle\Tests\Functional\Trait\MercureTrait;

final class LoadWithoutPropagationTest extends FunctionalTestCase
{
    use FixtureScenarioTrait;
    use MercureTrait;

    public function test_loading_fixtures_publishes_no_mercure_update_and_generates_no_imagine_variant(): void
    {
        $this->runCommandLine('doctrine:fixtures:load', 'cwa_image');

        self::assertNoMercureUpdatePublished();
        self::assertSame(0, self::countFileInfoRows('thumbnail'));
        self::assertSame(0, self::countFileInfoRows());
        $this->assertCommandOutputContains('The configured HTTP cache purger cannot purge the whole cache, so nothing was purged');
        $this->assertCommandOutputContains('Run cwa:api:imagine:generate to generate the image variants');
    }

    public function test_an_append_load_without_images_publishes_no_mercure_update_and_sends_no_per_write_purge(): void
    {
        $this->runCommandLine('doctrine:fixtures:load', 'cwa_append');

        $this->assertCommandOutputContains('CWA scaffold: created');
        self::assertNoMercureUpdatePublished();
        self::assertSame([], MockClientCallback::purgeRequests());
        $this->assertCommandOutputContains('The configured HTTP cache purger cannot purge the whole cache, so nothing was purged');
    }
}
