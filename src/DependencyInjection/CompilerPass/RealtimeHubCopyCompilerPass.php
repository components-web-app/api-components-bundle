<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\DependencyInjection\CompilerPass;

use Silverback\ApiComponentsBundle\DependencyInjection\RealtimeHubCopy;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

final class RealtimeHubCopyCompilerPass implements CompilerPassInterface
{
    public const array REMOVED_SERVICES = [
        'mercure.hub.%s.message_handler',
        'turbo.mercure.%s.broadcaster',
        'turbo.mercure.%s.renderer',
    ];

    public function process(ContainerBuilder $container): void
    {
        foreach (self::REMOVED_SERVICES as $id) {
            $container->removeDefinition(\sprintf($id, RealtimeHubCopy::HUB_NAME));
        }
    }
}
