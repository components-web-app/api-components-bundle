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

use Lexik\Bundle\JWTAuthenticationBundle\Encoder\LcobucciJWTEncoder;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWSProvider\LcobucciJWSProvider;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

/**
 * @author Daniel West <daniel@silverback.is>
 */
final class AccessTokenRefreshCompilerPass implements CompilerPassInterface
{
    public const string CHECKER_ID = 'silverback.api_components.security.access_token_refresh_checker';
    private const string ENCODER_ID = 'lexik_jwt_authentication.encoder';

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(self::CHECKER_ID) || !$container->has(self::ENCODER_ID)) {
            return;
        }

        $encoder = $container->findDefinition(self::ENCODER_ID);
        if (!self::isInstanceOfExactly($encoder, LcobucciJWTEncoder::class)) {
            return;
        }

        $provider = $encoder->getArguments()[0] ?? null;
        if ($provider instanceof Reference) {
            $provider = $container->findDefinition((string) $provider);
        }
        if (!$provider instanceof Definition || !self::isInstanceOfExactly($provider, LcobucciJWSProvider::class)) {
            return;
        }

        $arguments = $provider->getArguments();
        if (!isset($arguments[0], $arguments[1])) {
            return;
        }

        $container->getDefinition(self::CHECKER_ID)->setArguments([$arguments[0], $arguments[1], $arguments[3] ?? 0]);
    }

    private static function isInstanceOfExactly(Definition $definition, string $class): bool
    {
        return $class === $definition->getClass() && null === $definition->getFactory();
    }
}
