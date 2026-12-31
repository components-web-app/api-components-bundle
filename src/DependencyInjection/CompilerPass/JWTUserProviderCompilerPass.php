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
use Symfony\Contracts\Service\ResetInterface;

final class JWTUserProviderCompilerPass implements CompilerPassInterface
{
    public const string PROVIDER = 'lexik_jwt_authentication.security.jwt_user_provider';

    public function __construct(private readonly ?bool $lexikProviderResets = null)
    {
    }

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(self::PROVIDER)) {
            return;
        }
        $definition = $container->getDefinition(self::PROVIDER);
        $class = $definition->getClass();
        if (LexikJWTUserProvider::class !== $class) {
            return;
        }
        if (!($this->lexikProviderResets ?? (new \ReflectionClass($class))->implementsInterface(ResetInterface::class))) {
            $definition->setClass(JWTUserProvider::class);
        }
        foreach ([$definition, ...array_filter($container->getDefinitions(), static fn ($child): bool => $child instanceof ChildDefinition && self::PROVIDER === $child->getParent())] as $provider) {
            if (!$provider->hasTag('kernel.reset')) {
                $provider->addTag('kernel.reset', ['method' => 'reset']);
            }
        }
    }
}
