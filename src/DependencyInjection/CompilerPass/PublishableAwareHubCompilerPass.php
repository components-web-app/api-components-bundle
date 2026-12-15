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

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Mercure\HubInterface;

final class PublishableAwareHubCompilerPass implements CompilerPassInterface
{
    public const string HUB_ID = 'silverback.api_components.mercure.publishable_aware_hub';
    public const string HUB_NAME_PARAMETER = 'silverback.api_components.mercure.hub_name';
    public const string DEFAULT_HUB_ID = self::HUB_ID . '.default';
    private const int DECORATION_PRIORITY = -1;

    public function process(ContainerBuilder $container): void
    {
        $hub = $container->getDefinition(self::HUB_ID);
        $configuredHubId = self::configuredHubId($container);
        $defaultHubId = self::defaultHubId($container);

        if ($defaultHubId !== $configuredHubId) {
            $container->setDefinition(self::DEFAULT_HUB_ID, (clone $hub)->setDecoratedService($defaultHubId, null, self::DECORATION_PRIORITY));
        }

        $hub->setDecoratedService($configuredHubId, null, self::DECORATION_PRIORITY);
    }

    private static function configuredHubId(ContainerBuilder $container): string
    {
        $hubName = $container->getParameter(self::HUB_NAME_PARAMETER);

        return \is_string($hubName) ? \sprintf('mercure.hub.%s', $hubName) : self::defaultHubId($container);
    }

    private static function defaultHubId(ContainerBuilder $container): string
    {
        return (string) $container->getAlias(HubInterface::class);
    }
}
