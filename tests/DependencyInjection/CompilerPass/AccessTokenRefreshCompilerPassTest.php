<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\DependencyInjection\CompilerPass;

use Lexik\Bundle\JWTAuthenticationBundle\DependencyInjection\LexikJWTAuthenticationExtension;
use Lexik\Bundle\JWTAuthenticationBundle\Encoder\JWTEncoderInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Encoder\LcobucciJWTEncoder;
use Lexik\Bundle\JWTAuthenticationBundle\Encoder\WebTokenEncoder;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWSProvider\JWSProviderInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWSProvider\LcobucciJWSProvider;
use Lexik\Bundle\JWTAuthenticationBundle\Services\KeyLoader\RawKeyLoader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\DependencyInjection\CompilerPass\AccessTokenRefreshCompilerPass;
use Silverback\ApiComponentsBundle\Security\AccessTokenRefreshChecker;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

final class AccessTokenRefreshCompilerPassTest extends TestCase
{
    public function test_the_checker_takes_lexiks_key_loader_algorithm_and_clock_skew(): void
    {
        $container = self::container(['clock_skew' => 30, 'encoder' => ['signature_algorithm' => 'HS512']]);

        self::compile($container);

        self::assertEquals([new Reference('lexik_jwt_authentication.key_loader.raw'), 'HS512', 30], $container->getDefinition(AccessTokenRefreshCompilerPass::CHECKER_ID)->getArguments());
    }

    public function test_a_replaced_key_loader_is_followed(): void
    {
        $container = self::container();
        $container->register('app.key_loader', RawKeyLoader::class);
        $container->getDefinition('lexik_jwt_authentication.jws_provider.lcobucci')->replaceArgument(0, new Reference('app.key_loader'));

        self::compile($container);

        self::assertEquals([new Reference('app.key_loader'), 'RS256', 0], $container->getDefinition(AccessTokenRefreshCompilerPass::CHECKER_ID)->getArguments());
    }

    /**
     * @param callable(ContainerBuilder): mixed $change
     */
    #[DataProvider('unsupportedServices')]
    public function test_a_replaced_or_decorated_encoder_or_provider_leaves_the_checker_unconfigured(callable $change): void
    {
        $container = self::container();
        $change($container);

        self::compile($container);

        self::assertSame([], $container->getDefinition(AccessTokenRefreshCompilerPass::CHECKER_ID)->getArguments());
    }

    /**
     * @return iterable<string, array{callable(ContainerBuilder): mixed}>
     */
    public static function unsupportedServices(): iterable
    {
        yield 'the web-token encoder' => [static function (ContainerBuilder $container): void {
            $container->register('lexik_jwt_authentication.encoder.web_token', WebTokenEncoder::class)->setArguments([null, null]);
            $container->setAlias('lexik_jwt_authentication.encoder', 'lexik_jwt_authentication.encoder.web_token')->setPublic(true);
        }];
        yield 'a decorated encoder' => [static fn (ContainerBuilder $container) => $container->register('app.encoder', self::createStub(JWTEncoderInterface::class)::class)->setDecoratedService('lexik_jwt_authentication.encoder')];
        yield 'an encoder built by a factory' => [static fn (ContainerBuilder $container) => $container->getDefinition('lexik_jwt_authentication.encoder.lcobucci')->setFactory([self::class, 'create'])];
        yield 'an encoder subclass' => [static fn (ContainerBuilder $container) => $container->getDefinition('lexik_jwt_authentication.encoder.lcobucci')->setClass(self::createStub(LcobucciJWTEncoder::class)::class)];
        yield 'a decorated provider' => [static fn (ContainerBuilder $container) => $container->register('app.provider', self::createStub(JWSProviderInterface::class)::class)->setDecoratedService('lexik_jwt_authentication.jws_provider.lcobucci')];
        yield 'a provider subclass' => [static fn (ContainerBuilder $container) => $container->getDefinition('lexik_jwt_authentication.jws_provider.lcobucci')->setClass(self::createStub(LcobucciJWSProvider::class)::class)];
    }

    public function test_without_lexiks_encoder_the_checker_is_left_unconfigured(): void
    {
        $container = new ContainerBuilder();
        $container->register(AccessTokenRefreshCompilerPass::CHECKER_ID, AccessTokenRefreshChecker::class);

        (new AccessTokenRefreshCompilerPass())->process($container);

        self::assertSame([], $container->getDefinition(AccessTokenRefreshCompilerPass::CHECKER_ID)->getArguments());
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function container(array $config = []): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', false);
        (new LexikJWTAuthenticationExtension())->load([$config + ['secret_key' => 'secret']], $container);
        $container->register(AccessTokenRefreshCompilerPass::CHECKER_ID, AccessTokenRefreshChecker::class)->setPublic(true);
        foreach (array_keys($container->getDefinitions()) as $id) {
            if (!preg_match('/^(service_container|lexik_jwt_authentication\.(encoder|jws_provider|key_loader)\..+|' . preg_quote(AccessTokenRefreshCompilerPass::CHECKER_ID, '/') . ')$/', $id)) {
                $container->removeDefinition($id);
            }
        }
        foreach ($container->getAliases() as $id => $alias) {
            if (!$container->has((string) $alias)) {
                $container->removeAlias($id);
            }
        }

        return $container;
    }

    private static function compile(ContainerBuilder $container): void
    {
        $container->getCompilerPassConfig()->setRemovingPasses([]);
        $container->getCompilerPassConfig()->setAfterRemovingPasses([]);
        $container->addCompilerPass(new AccessTokenRefreshCompilerPass(), PassConfig::TYPE_BEFORE_REMOVING);
        $container->compile();
    }
}
