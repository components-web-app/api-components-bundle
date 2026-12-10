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

use Silverback\ApiComponentsBundle\Security\ClientAddressResolverInterface;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\LogicException;
use Symfony\Component\DependencyInjection\Reference;

final class McpCompilerPass implements CompilerPassInterface
{
    public const string TOOLS_ID = 'silverback.api_components.mcp.tools';
    public const string HANDLER_ID = 'api_platform.mcp.handler';
    public const string SERVER = 'cwa';
    public const string DNS_REBINDING_HOSTS_ID = 'silverback.api_components.mcp.dns_rebinding_hosts';
    private const string MIDDLEWARE_FACTORY_ID = 'mcp.server.' . self::SERVER . '.middleware_factory';

    public function process(ContainerBuilder $container): void
    {
        if ($container->hasDefinition(self::TOOLS_ID) && !$container->has(self::HANDLER_ID)) {
            throw new LogicException('silverback_api_components.mcp.enabled needs the MCP support of API Platform. Remove `mcp: false` from the api_platform configuration, and check that symfony/object-mapper is in `require`, not `require-dev`.');
        }

        if ($container->hasDefinition(self::TOOLS_ID) && $container->hasDefinition(self::MIDDLEWARE_FACTORY_ID)) {
            $container->getDefinition(self::MIDDLEWARE_FACTORY_ID)->setFactory([new Reference(self::DNS_REBINDING_HOSTS_ID), 'middlewareFactory']);
        }

        if (!$container->hasAlias(ClientAddressResolverInterface::SERVICE_ID)) {
            return;
        }
        $id = (string) $container->getAlias(ClientAddressResolverInterface::SERVICE_ID);
        if (!$container->has($id)) {
            throw new LogicException(\sprintf('silverback_api_components.client_address_resolver names the service "%s", which does not exist.', $id));
        }
        $class = $container->getParameterBag()->resolveValue($container->findDefinition($id)->getClass());
        if (!is_subclass_of($class, ClientAddressResolverInterface::class)) {
            throw new LogicException(\sprintf('silverback_api_components.client_address_resolver names the service "%s", which does not implement %s.', $id, ClientAddressResolverInterface::class));
        }
    }
}
