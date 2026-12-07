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

final class RefreshTokenStorageCompilerPass implements CompilerPassInterface
{
    public const string HANDLER_ID_PARAMETER = 'silverback.api_components.refresh_token.handler_id';
    public const string OPTIONS_PARAMETER = 'silverback.api_components.refresh_token.options';

    public function process(ContainerBuilder $container): void
    {
        $options = $container->getParameter(self::OPTIONS_PARAMETER);
        if ([] === $options) {
            return;
        }

        $container->findDefinition($container->getParameter(self::HANDLER_ID_PARAMETER))->setArgument('$options', $options);
    }
}
