<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle;

use Doctrine\Bundle\DoctrineBundle\DependencyInjection\Compiler\DoctrineOrmMappingsPass;
use Silverback\ApiComponentsBundle\DependencyInjection\CompilerPass\AccessTokenRefreshCompilerPass;
use Silverback\ApiComponentsBundle\DependencyInjection\CompilerPass\AdminRoleHierarchyCompilerPass;
use Silverback\ApiComponentsBundle\DependencyInjection\CompilerPass\ApiPlatformCompilerPass;
use Silverback\ApiComponentsBundle\DependencyInjection\CompilerPass\AuthenticationHandlerReferenceCompilerPass;
use Silverback\ApiComponentsBundle\DependencyInjection\CompilerPass\ClientAddressResolverCompilerPass;
use Silverback\ApiComponentsBundle\DependencyInjection\CompilerPass\DataCollectorCompilerPass;
use Silverback\ApiComponentsBundle\DependencyInjection\CompilerPass\DoctrineOrmCompilerPass;
use Silverback\ApiComponentsBundle\DependencyInjection\CompilerPass\FlysystemCompilerPass;
use Silverback\ApiComponentsBundle\DependencyInjection\CompilerPass\ImagineCompilerPass;
use Silverback\ApiComponentsBundle\DependencyInjection\CompilerPass\McpCompilerPass;
use Silverback\ApiComponentsBundle\DependencyInjection\CompilerPass\PublishableAwareHubCompilerPass;
use Silverback\ApiComponentsBundle\DependencyInjection\CompilerPass\RealtimeHubCopyCompilerPass;
use Silverback\ApiComponentsBundle\DependencyInjection\CompilerPass\RefreshTokenStorageCompilerPass;
use Silverback\ApiComponentsBundle\DependencyInjection\CompilerPass\SerializerCompilerPass;
use Silverback\ApiComponentsBundle\DependencyInjection\CompilerPass\ValidatorCompilerPass;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Bundle\Bundle;

/**
 * @author Daniel West <daniel@silverback.is>
 */
class SilverbackApiComponentsBundle extends Bundle
{
    public function build(ContainerBuilder $container): void
    {
        parent::build($container);

        // run before the doctrine listeners are parsed - we may be removing it
        $container->addCompilerPass(new ApiPlatformCompilerPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, 1);
        $container->addCompilerPass(new SerializerCompilerPass());
        $container->addCompilerPass(new ValidatorCompilerPass());
        $container->addCompilerPass(new FlysystemCompilerPass());
        $container->addCompilerPass(new McpCompilerPass());
        $container->addCompilerPass(new ClientAddressResolverCompilerPass());
        $container->addCompilerPass(new PublishableAwareHubCompilerPass());
        $container->addCompilerPass(new RealtimeHubCopyCompilerPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, 10);
        $container->addCompilerPass(new AccessTokenRefreshCompilerPass(), PassConfig::TYPE_BEFORE_REMOVING);
        $container->addCompilerPass(new AdminRoleHierarchyCompilerPass());
        $container->addCompilerPass(new DataCollectorCompilerPass());
        $container->addCompilerPass(new AuthenticationHandlerReferenceCompilerPass());
        $container->addCompilerPass(new RefreshTokenStorageCompilerPass());

        if (class_exists(DoctrineOrmMappingsPass::class)) {
            $container->addCompilerPass(new DoctrineOrmCompilerPass());
        }

        $bundles = $container->getParameter('kernel.bundles');
        $imagineEnabled = isset($bundles['LiipImagineBundle']);
        $container->setParameter('api_components.imagine_enabled', $imagineEnabled);
        if ($imagineEnabled) {
            $container->addCompilerPass(new ImagineCompilerPass());
        }
    }
}
