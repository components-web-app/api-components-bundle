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
use Symfony\Contracts\Service\ResetInterface;

final class JWTUserProviderCompilerPassTest extends TestCase
{
    public function test_lexiks_provider_and_every_provider_made_from_it_use_the_bundles_class_and_are_reset_between_requests(): void
    {
        $container = new ContainerBuilder();
        $container->register(JWTUserProviderCompilerPass::PROVIDER, LexikJWTUserProvider::class)->setArguments([null]);
        $container->setDefinition('other', new ChildDefinition('app.other'));
        $container->setDefinition('security.user.provider.concrete.jwt', new ChildDefinition(JWTUserProviderCompilerPass::PROVIDER))->replaceArgument(0, 'App\\Entity\\User');

        (new JWTUserProviderCompilerPass(false))->process($container);

        $provider = $container->getDefinition(JWTUserProviderCompilerPass::PROVIDER);
        $child = $container->getDefinition('security.user.provider.concrete.jwt');
        self::assertSame([JWTUserProvider::class, null, [['method' => 'reset']], [['method' => 'reset']], []], [$provider->getClass(), $child->getClass(), $provider->getTag('kernel.reset'), $child->getTag('kernel.reset'), $container->getDefinition('other')->getTags()]);
    }

    public function test_a_lexik_provider_that_resets_itself_is_kept_and_every_provider_made_from_it_is_reset_too(): void
    {
        $container = new ContainerBuilder();
        $container->register(JWTUserProviderCompilerPass::PROVIDER, LexikJWTUserProvider::class)->addTag('kernel.reset', ['method' => 'reset']);
        $container->setDefinition('security.user.provider.concrete.jwt', new ChildDefinition(JWTUserProviderCompilerPass::PROVIDER));

        (new JWTUserProviderCompilerPass(true))->process($container);

        $provider = $container->getDefinition(JWTUserProviderCompilerPass::PROVIDER);
        self::assertSame([LexikJWTUserProvider::class, [['method' => 'reset']], [['method' => 'reset']]], [$provider->getClass(), $provider->getTag('kernel.reset'), $container->getDefinition('security.user.provider.concrete.jwt')->getTag('kernel.reset')]);
    }

    public function test_with_the_installed_lexik_the_bundles_provider_is_used_unless_lexiks_resets_itself(): void
    {
        $container = new ContainerBuilder();
        $container->register(JWTUserProviderCompilerPass::PROVIDER, LexikJWTUserProvider::class);

        (new JWTUserProviderCompilerPass())->process($container);

        self::assertSame((new \ReflectionClass(LexikJWTUserProvider::class))->implementsInterface(ResetInterface::class) ? LexikJWTUserProvider::class : JWTUserProvider::class, $container->getDefinition(JWTUserProviderCompilerPass::PROVIDER)->getClass());
    }

    public function test_a_provider_an_application_replaced_is_left_alone(): void
    {
        $container = new ContainerBuilder();
        $container->register(JWTUserProviderCompilerPass::PROVIDER, 'App\\Security\\UserProvider');

        (new JWTUserProviderCompilerPass())->process($container);

        self::assertSame(['App\\Security\\UserProvider', []], [$container->getDefinition(JWTUserProviderCompilerPass::PROVIDER)->getClass(), $container->getDefinition(JWTUserProviderCompilerPass::PROVIDER)->getTags()]);
    }

    public function test_nothing_happens_without_lexiks_provider(): void
    {
        $container = new ContainerBuilder();

        (new JWTUserProviderCompilerPass())->process($container);

        self::assertFalse($container->hasDefinition(JWTUserProviderCompilerPass::PROVIDER));
    }
}
