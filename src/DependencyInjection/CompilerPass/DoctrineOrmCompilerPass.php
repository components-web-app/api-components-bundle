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

use Cwa\ApiBundle\Action\ChangeHistory\ChangeHistoryRouteLoader;
use Cwa\ApiBundle\Mcp\SignIn\SignInRouteLoader;
use Doctrine\Bundle\DoctrineBundle\DependencyInjection\Compiler\DoctrineOrmMappingsPass;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * @author Daniel West <daniel@silverback.is>
 */
final class DoctrineOrmCompilerPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        $bundleRoot = $container->getParameter('kernel.bundles_metadata')['CwaApiBundle']['path'];
        $areas = ['Core', 'Component', 'User', 'Utility', 'Report', 'Security', 'TwoFactor', 'Sso', 'AuditLog'];
        DoctrineOrmMappingsPass::createAttributeMappingDriver(
            array_map(static fn (string $area): string => 'Cwa\\ApiBundle\\Entity\\' . $area, $areas),
            array_map(static fn (string $area): string => $bundleRoot . '/Entity/' . $area, $areas),
            ['api_components.orm.manager_name.default']
        )->process($container);

        if ($container->hasParameter(SignInRouteLoader::ENABLED_PARAMETER) && $container->getParameter(SignInRouteLoader::ENABLED_PARAMETER)) {
            DoctrineOrmMappingsPass::createAttributeMappingDriver(
                ['Cwa\ApiBundle\Mcp\SignIn\Entity'],
                [$bundleRoot . '/Mcp/SignIn/Entity'],
                ['api_components.orm.manager_name.default']
            )->process($container);
        }
        if ($container->hasParameter(ChangeHistoryRouteLoader::ENABLED_PARAMETER) && $container->getParameter(ChangeHistoryRouteLoader::ENABLED_PARAMETER)) {
            DoctrineOrmMappingsPass::createAttributeMappingDriver(
                ['Cwa\ApiBundle\ChangeHistory\Entity'],
                [$bundleRoot . '/ChangeHistory/Entity'],
                ['api_components.orm.manager_name.default']
            )->process($container);
        }
    }
}
