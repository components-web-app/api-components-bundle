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

use Silverback\ApiComponentsBundle\Mcp\SignIn\ClientAddressResolverInterface;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\LogicException;

final class McpCompilerPass implements CompilerPassInterface
{
    public const string TOOLS_ID = 'silverback.api_components.mcp.tools';
    public const string HANDLER_ID = 'api_platform.mcp.handler';

    public function process(ContainerBuilder $container): void
    {
        if ($container->hasDefinition(self::TOOLS_ID) && !$container->has(self::HANDLER_ID)) {
            throw new LogicException('silverback_api_components.mcp.enabled needs the MCP support of API Platform. Remove `mcp: false` from the api_platform configuration, and check that symfony/object-mapper is in `require`, not `require-dev`.');
        }

        if (!$container->hasAlias(ClientAddressResolverInterface::SERVICE_ID)) {
            return;
        }
        $id = (string) $container->getAlias(ClientAddressResolverInterface::SERVICE_ID);
        if (!$container->has($id)) {
            throw new LogicException(\sprintf('silverback_api_components.mcp.sign_in.client_address_resolver names the service "%s", which does not exist.', $id));
        }
        $class = $container->getParameterBag()->resolveValue($container->findDefinition($id)->getClass());
        if (!is_subclass_of($class, ClientAddressResolverInterface::class)) {
            throw new LogicException(\sprintf('silverback_api_components.mcp.sign_in.client_address_resolver names the service "%s", which does not implement %s.', $id, ClientAddressResolverInterface::class));
        }
    }
}
