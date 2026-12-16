<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\DependencyInjection\CompilerPass;

use Cwa\ApiBundle\DataCollector\CwaCollectorData;
use Cwa\ApiBundle\DataCollector\CwaDataCollector;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

final class DataCollectorCompilerPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        if ($container->hasDefinition('profiler')) {
            return;
        }

        $container->removeDefinition('cwa_api.data_collector');
        $container->removeAlias(CwaDataCollector::class);
        $container->removeDefinition('cwa_api.data_collector.data');
        $container->removeAlias(CwaCollectorData::class);
    }
}
