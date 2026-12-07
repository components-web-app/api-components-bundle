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

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Mercure\HubInterface;

trait MercureHubTrait
{
    private static function configuredHubId(ContainerBuilder $container): string
    {
        $hubName = $container->getParameter(RealtimeHubCompilerPass::HUB_NAME_PARAMETER);

        return \is_string($hubName) ? \sprintf('mercure.hub.%s', $hubName) : self::defaultHubId($container);
    }

    private static function defaultHubId(ContainerBuilder $container): string
    {
        return (string) $container->getAlias(HubInterface::class);
    }
}
