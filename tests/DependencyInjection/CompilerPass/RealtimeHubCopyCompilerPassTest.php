<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\DependencyInjection\CompilerPass;

use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\DependencyInjection\CompilerPass\RealtimeHubCopyCompilerPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;

class RealtimeHubCopyCompilerPassTest extends TestCase
{
    public function test_only_the_realtime_hub_copy_loses_its_message_handler_and_turbo_transport(): void
    {
        $container = new ContainerBuilder();
        $ids = [];
        foreach (['default', 'cwa_realtime'] as $hub) {
            foreach (['mercure.hub.%s', 'mercure.hub.%s.message_handler', 'turbo.mercure.%s.broadcaster', 'turbo.mercure.%s.renderer'] as $id) {
                $container->register($ids[] = \sprintf($id, $hub));
            }
        }

        (new RealtimeHubCopyCompilerPass())->process($container);

        self::assertSame(['mercure.hub.default', 'mercure.hub.default.message_handler', 'turbo.mercure.default.broadcaster', 'turbo.mercure.default.renderer', 'mercure.hub.cwa_realtime'], array_values(array_filter($ids, $container->hasDefinition(...))));
    }
}
