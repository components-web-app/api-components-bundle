<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\DependencyInjection\CompilerPass;

use Cwa\ApiBundle\DependencyInjection\CompilerPass\JWTUserProviderCompilerPass;
use Cwa\ApiBundle\Security\User\JWTUserProvider;
use Lexik\Bundle\JWTAuthenticationBundle\Security\User\JWTUserProvider as LexikJWTUserProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\ContainerBuilder;

final class JWTUserProviderCompilerPassTest extends TestCase
{
    public function test_lexiks_provider_and_every_provider_made_from_it_use_the_bundles_class(): void
    {
        $container = new ContainerBuilder();
        $container->register(JWTUserProviderCompilerPass::PROVIDER, LexikJWTUserProvider::class)->setArguments([null]);
        $container->setDefinition('security.user.provider.concrete.jwt', new ChildDefinition(JWTUserProviderCompilerPass::PROVIDER))->replaceArgument(0, 'App\\Entity\\User');

        (new JWTUserProviderCompilerPass())->process($container);

        self::assertSame([JWTUserProvider::class, null], [$container->getDefinition(JWTUserProviderCompilerPass::PROVIDER)->getClass(), $container->getDefinition('security.user.provider.concrete.jwt')->getClass()]);
    }

    public function test_a_provider_an_application_replaced_is_left_alone(): void
    {
        $container = new ContainerBuilder();
        $container->register(JWTUserProviderCompilerPass::PROVIDER, 'App\\Security\\UserProvider');

        (new JWTUserProviderCompilerPass())->process($container);

        self::assertSame('App\\Security\\UserProvider', $container->getDefinition(JWTUserProviderCompilerPass::PROVIDER)->getClass());
    }

    public function test_nothing_happens_without_lexiks_provider(): void
    {
        $container = new ContainerBuilder();

        (new JWTUserProviderCompilerPass())->process($container);

        self::assertFalse($container->hasDefinition(JWTUserProviderCompilerPass::PROVIDER));
    }
}
