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

use Cwa\ApiBundle\Serializer\MappingLoader\CwaResourceLoader;
use Cwa\ApiBundle\Serializer\MappingLoader\PublishableLoader;
use Cwa\ApiBundle\Serializer\MappingLoader\TimestampedLoader;
use Cwa\ApiBundle\Serializer\MappingLoader\UploadableLoader;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/**
 * @author Vincent Chalamon <vincent@les-tilleuls.coop>
 */
final class SerializerCompilerPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        $definitions = ['serializer.mapping.chain_loader', 'serializer.mapping.cache_warmer'];
        foreach ($definitions as $definitonId) {
            $definition = $container->getDefinition($definitonId);
            $definition->replaceArgument(
                0,
                array_merge(
                    $definition->getArgument(0),
                    [
                        new Reference(PublishableLoader::class),
                        new Reference(TimestampedLoader::class),
                        new Reference(CwaResourceLoader::class),
                        new Reference(UploadableLoader::class),
                    ]
                )
            );
        }
    }
}
