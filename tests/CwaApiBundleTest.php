<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests;

use Cwa\ApiBundle\CwaApiBundle;
use Cwa\ApiBundle\DependencyInjection\CompilerPass\JWTUserProviderCompilerPass;
use Cwa\ApiBundle\DependencyInjection\CompilerPass\PublishableAwareHubCompilerPass;
use Cwa\ApiBundle\DependencyInjection\CompilerPass\RealtimeHubCopyCompilerPass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Messenger\DependencyInjection\MessengerPass;

class CwaApiBundleTest extends TestCase
{
    public function test_the_hubs_are_decorated_and_the_jwt_user_provider_replaced_before_the_container_is_optimised(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.bundles', []);

        (new CwaApiBundle())->build($container);

        $passes = array_map(static fn (CompilerPassInterface $pass): string => $pass::class, $container->getCompilerPassConfig()->getBeforeOptimizationPasses());
        self::assertContains(PublishableAwareHubCompilerPass::class, $passes);
        self::assertContains(JWTUserProviderCompilerPass::class, $passes);
    }

    public function test_the_realtime_hub_copy_loses_its_handlers_before_messenger_collects_them(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.bundles', []);

        (new CwaApiBundle())->build($container);

        $container->addCompilerPass(new MessengerPass());
        $passes = array_map(static fn (CompilerPassInterface $pass): string => $pass::class, $container->getCompilerPassConfig()->getBeforeOptimizationPasses());
        self::assertLessThan(array_search(MessengerPass::class, $passes, true), array_search(RealtimeHubCopyCompilerPass::class, $passes, true));
    }

    public function test_the_imagine_switch_follows_whether_liip_imagine_is_registered(): void
    {
        $without = new ContainerBuilder();
        $without->setParameter('kernel.bundles', []);
        $with = new ContainerBuilder();
        $with->setParameter('kernel.bundles', ['LiipImagineBundle' => \stdClass::class]);

        (new CwaApiBundle())->build($without);
        (new CwaApiBundle())->build($with);

        self::assertFalse($without->getParameter('cwa_api.imagine_enabled'));
        self::assertTrue($with->getParameter('cwa_api.imagine_enabled'));
    }
}
