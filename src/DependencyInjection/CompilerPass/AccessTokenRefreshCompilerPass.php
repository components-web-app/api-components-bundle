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
    private const string PROVIDER_ID = 'lexik_jwt_authentication.jws_provider.lcobucci';

    /**
     * @return array<string, mixed>
     */
    public static function lexikArguments(): array
    {
        return [
            '$keyLoader' => new Reference('lexik_jwt_authentication.key_loader.raw'),
            '$algorithm' => '%lexik_jwt_authentication.encoder.signature_algorithm%',
            '$clockSkew' => '%lexik_jwt_authentication.clock_skew%',
        ];
    }

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(self::CHECKER_ID)) {
            return;
        }
        if (!self::usesLexiksLcobucciEncoder($container)) {
            $container->getDefinition(self::CHECKER_ID)->setArguments([]);
        }
    }

    private static function usesLexiksLcobucciEncoder(ContainerBuilder $container): bool
    {
        return $container->has(self::ENCODER_ID)
            && $container->hasDefinition(self::PROVIDER_ID)
            && self::isInstanceOfExactly($container->findDefinition(self::ENCODER_ID), LcobucciJWTEncoder::class)
            && self::isInstanceOfExactly($container->getDefinition(self::PROVIDER_ID), LcobucciJWSProvider::class);
    }

    private static function isInstanceOfExactly(Definition $definition, string $class): bool
    {
        return $class === $definition->getClass() && null === $definition->getFactory();
    }
}
