<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\DependencyInjection\CompilerPass;

use Cwa\ApiBundle\Security\User\JWTUserProvider;
use Lexik\Bundle\JWTAuthenticationBundle\Security\User\JWTUserProvider as LexikJWTUserProvider;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

final class JWTUserProviderCompilerPass implements CompilerPassInterface
{
    public const string PROVIDER = 'lexik_jwt_authentication.security.jwt_user_provider';

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(self::PROVIDER)) {
            return;
        }
        $definition = $container->getDefinition(self::PROVIDER);
        if (LexikJWTUserProvider::class !== $definition->getClass()) {
            return;
        }
        $definition->setClass(JWTUserProvider::class)->addTag('kernel.reset', ['method' => 'reset']);
        foreach ($container->getDefinitions() as $child) {
            if ($child instanceof ChildDefinition && self::PROVIDER === $child->getParent()) {
                $child->addTag('kernel.reset', ['method' => 'reset']);
            }
        }
    }
}
