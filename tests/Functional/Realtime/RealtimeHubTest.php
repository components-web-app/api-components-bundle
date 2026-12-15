<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Functional\Realtime;

use Silverback\ApiComponentsBundle\DataProcessor\StateProcessor\RealtimeEventStateProcessor;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Stub\HubStub;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\HubRegistry;
use Symfony\Component\Mercure\Update;
use Symfony\Component\Messenger\MessageBusInterface;

final class RealtimeHubTest extends FunctionalTestCase
{
    public function test_the_realtime_channel_publishes_through_the_hub_the_bundle_adds(): void
    {
        static::bootKernel();
        $container = static::getContainer();

        self::assertSame($container->get('mercure.hub.cwa_realtime'), $container->get(RealtimeEventStateProcessor::HUB_ID));
    }

    public function test_the_application_default_hub_stays_the_default_hub(): void
    {
        static::bootKernel();
        $container = static::getContainer();

        self::assertSame($container->get('mercure.hub.default'), $container->get(HubInterface::class));
        self::assertSame($container->get('mercure.hub.default'), $container->get(HubRegistry::class)->getHub());
        self::assertNotSame($container->get('mercure.hub.cwa_realtime'), $container->get(HubInterface::class));
    }

    public function test_an_update_dispatched_on_the_bus_is_published_once(): void
    {
        static::bootKernel();
        HubStub::clearPublished();

        static::getContainer()->get(MessageBusInterface::class)->dispatch(new Update('https://example.com/topic', '{}'));

        self::assertCount(1, HubStub::getPublished());
    }
}
