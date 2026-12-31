<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle;

use Cwa\ApiBundle\DependencyInjection\CompilerPass\AccessTokenRefreshCompilerPass;
use Cwa\ApiBundle\DependencyInjection\CompilerPass\AdminRoleHierarchyCompilerPass;
use Cwa\ApiBundle\DependencyInjection\CompilerPass\ApiPlatformCompilerPass;
use Cwa\ApiBundle\DependencyInjection\CompilerPass\AuthenticationHandlerReferenceCompilerPass;
use Cwa\ApiBundle\DependencyInjection\CompilerPass\ClientAddressResolverCompilerPass;
use Cwa\ApiBundle\DependencyInjection\CompilerPass\DataCollectorCompilerPass;
use Cwa\ApiBundle\DependencyInjection\CompilerPass\DoctrineOrmCompilerPass;
use Cwa\ApiBundle\DependencyInjection\CompilerPass\FlysystemCompilerPass;
use Cwa\ApiBundle\DependencyInjection\CompilerPass\ImagineCompilerPass;
use Cwa\ApiBundle\DependencyInjection\CompilerPass\JWTUserProviderCompilerPass;
use Cwa\ApiBundle\DependencyInjection\CompilerPass\McpCompilerPass;
use Cwa\ApiBundle\DependencyInjection\CompilerPass\PublishableAwareHubCompilerPass;
use Cwa\ApiBundle\DependencyInjection\CompilerPass\RealtimeHubCopyCompilerPass;
use Cwa\ApiBundle\DependencyInjection\CompilerPass\RefreshTokenStorageCompilerPass;
use Cwa\ApiBundle\DependencyInjection\CompilerPass\SerializerCompilerPass;
use Cwa\ApiBundle\DependencyInjection\CompilerPass\ValidatorCompilerPass;
use Doctrine\Bundle\DoctrineBundle\DependencyInjection\Compiler\DoctrineOrmMappingsPass;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Bundle\Bundle;

/**
 * @author Daniel West <daniel@silverback.is>
 */
class CwaApiBundle extends Bundle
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
        $container->addCompilerPass(new JWTUserProviderCompilerPass());
        $container->addCompilerPass(new RefreshTokenStorageCompilerPass());

        if (class_exists(DoctrineOrmMappingsPass::class)) {
            $container->addCompilerPass(new DoctrineOrmCompilerPass());
        }

        $bundles = $container->getParameter('kernel.bundles');
        $imagineEnabled = isset($bundles['LiipImagineBundle']);
        $container->setParameter('cwa_api.imagine_enabled', $imagineEnabled);
        if ($imagineEnabled) {
            $container->addCompilerPass(new ImagineCompilerPass());
        }
    }
}
