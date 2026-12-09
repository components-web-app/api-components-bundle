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

use Doctrine\Bundle\DoctrineBundle\DependencyInjection\Compiler\DoctrineOrmMappingsPass;
use Silverback\ApiComponentsBundle\ChangeHistory\ChangeHistoryRouteLoader;
use Silverback\ApiComponentsBundle\Mcp\SignIn\SignInRouteLoader;
use Silverback\ApiComponentsBundle\Sso\SsoRouteLoader;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * @author Daniel West <daniel@silverback.is>
 */
final class DoctrineOrmCompilerPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        $bundleRoot = $container->getParameter('kernel.bundles_metadata')['SilverbackApiComponentsBundle']['path'];
        $mappingPass = DoctrineOrmMappingsPass::createAttributeMappingDriver(
            ['Silverback\ApiComponentsBundle\Entity'],
            [$bundleRoot . '/Entity'],
            ['api_components.orm.manager_name.default']
        );
        $mappingPass->process($container);
        DoctrineOrmMappingsPass::createAttributeMappingDriver(
            ['Silverback\ApiComponentsBundle\Security\Entity'],
            [$bundleRoot . '/Security/Entity'],
            ['api_components.orm.manager_name.default']
        )->process($container);

        DoctrineOrmMappingsPass::createAttributeMappingDriver(
            ['Silverback\ApiComponentsBundle\TwoFactor\Entity'],
            [$bundleRoot . '/TwoFactor/Entity'],
            ['api_components.orm.manager_name.default']
        )->process($container);
        DoctrineOrmMappingsPass::createAttributeMappingDriver(
            ['Silverback\ApiComponentsBundle\AuditLog\Entity'],
            [$bundleRoot . '/AuditLog/Entity'],
            ['api_components.orm.manager_name.default']
        )->process($container);

        if ($container->hasParameter(SignInRouteLoader::ENABLED_PARAMETER) && $container->getParameter(SignInRouteLoader::ENABLED_PARAMETER)) {
            DoctrineOrmMappingsPass::createAttributeMappingDriver(
                ['Silverback\ApiComponentsBundle\Mcp\SignIn\Entity'],
                [$bundleRoot . '/Mcp/SignIn/Entity'],
                ['api_components.orm.manager_name.default']
            )->process($container);
        }
        if ($container->hasParameter(SsoRouteLoader::ENABLED_PARAMETER) && $container->getParameter(SsoRouteLoader::ENABLED_PARAMETER)) {
            DoctrineOrmMappingsPass::createAttributeMappingDriver(
                ['Silverback\ApiComponentsBundle\Sso\Entity'],
                [$bundleRoot . '/Sso/Entity'],
                ['api_components.orm.manager_name.default']
            )->process($container);
        }
        if ($container->hasParameter(ChangeHistoryRouteLoader::ENABLED_PARAMETER) && $container->getParameter(ChangeHistoryRouteLoader::ENABLED_PARAMETER)) {
            DoctrineOrmMappingsPass::createAttributeMappingDriver(
                ['Silverback\ApiComponentsBundle\ChangeHistory\Entity'],
                [$bundleRoot . '/ChangeHistory/Entity'],
                ['api_components.orm.manager_name.default']
            )->process($container);
        }
    }
}
