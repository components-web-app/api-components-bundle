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

use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

final class AuthenticationHandlerReferenceCompilerPass implements CompilerPassInterface
{
    public const string CUSTOM_SUCCESS_HANDLER = 'security.authentication.custom_success_handler';
    public const string CUSTOM_FAILURE_HANDLER = 'security.authentication.custom_failure_handler';

    public function process(ContainerBuilder $container): void
    {
        foreach ($container->getDefinitions() as $definition) {
            if (!$definition instanceof ChildDefinition || !\in_array($definition->getParent(), [self::CUSTOM_SUCCESS_HANDLER, self::CUSTOM_FAILURE_HANDLER], true)) {
                continue;
            }
            $arguments = $definition->getArguments();
            $key = \array_key_exists('index_0', $arguments) ? 'index_0' : 0;
            $handler = $arguments[$key] ?? null;
            if (!$handler instanceof ChildDefinition || [] !== $handler->getArguments() || [] !== $handler->getMethodCalls() || [] !== $handler->getChanges()) {
                continue;
            }
            $arguments[$key] = new Reference($handler->getParent());
            $definition->setArguments($arguments);
        }
    }
}
