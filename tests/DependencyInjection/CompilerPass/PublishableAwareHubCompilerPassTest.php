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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\DependencyInjection\CompilerPass\PublishableAwareHubCompilerPass;
use Silverback\ApiComponentsBundle\DependencyInjection\CompilerPass\RealtimeHubCompilerPass;
use Silverback\ApiComponentsBundle\Mercure\PublishableAwareHub;
use Symfony\Bundle\MercureBundle\DependencyInjection\MercureExtension;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Mercure\Hub;
use Symfony\Component\Mercure\HubInterface;

class PublishableAwareHubCompilerPassTest extends TestCase
{
    /**
     * @return iterable<string, array{list<string>, ?string, array<string, bool>}>
     */
    public static function hubs(): iterable
    {
        yield 'the default hub when no hub name is configured' => [['default'], null, ['default' => true]];
        yield 'a hub that is not named default when no hub name is configured' => [['main'], null, ['main' => true]];
        yield 'one hub named main' => [['main'], 'main', ['main' => true]];
        yield 'the configured hub, and the default hub resource updates go to' => [['default', 'main', 'other'], 'main', ['default' => true, 'main' => true, 'other' => false]];
    }

    /**
     * @param list<string>        $hubNames
     * @param array<string, bool> $expected
     */
    #[DataProvider('hubs')]
    public function test_the_hubs_the_bundle_uses_are_publishable_aware_and_the_realtime_copy_is_not(array $hubNames, ?string $hubName, array $expected): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', false);
        $container->setParameter('kernel.bundles', []);
        (new MercureExtension())->load([['hubs' => array_fill_keys($hubNames, ['url' => 'https://example.com/.well-known/mercure', 'protocol_version' => '1.0', 'jwt' => ['value' => 'jwt']])]], $container);
        $container->setParameter(RealtimeHubCompilerPass::HUB_NAME_PARAMETER, $hubName);
        $container->setDefinition(PublishableAwareHubCompilerPass::HUB_ID, self::bundleServices()->getDefinition(PublishableAwareHubCompilerPass::HUB_ID));
        foreach ($container->getDefinition(PublishableAwareHubCompilerPass::HUB_ID)->getArguments() as $argument) {
            \assert($argument instanceof Reference);
            if ('.inner' !== (string) $argument) {
                $container->register((string) $argument)->setSynthetic(true);
            }
        }
        $container->addCompilerPass(new RealtimeHubCompilerPass());
        $container->addCompilerPass(new PublishableAwareHubCompilerPass());
        $aliases = [];
        foreach ([...array_map(static fn (string $name): string => 'mercure.hub.' . $name, $hubNames), RealtimeHubCompilerPass::HUB_ID] as $id) {
            $aliases[$id] = 'test.' . $id;
            $container->setAlias($aliases[$id], $id)->setPublic(true);
        }

        $container->compile();

        $decorated = [];
        foreach ($hubNames as $name) {
            $decorated[$name] = is_a((string) $container->findDefinition($aliases['mercure.hub.' . $name])->getClass(), PublishableAwareHub::class, true);
        }
        self::assertSame($expected, $decorated);
        self::assertContains($container->findDefinition($aliases[RealtimeHubCompilerPass::HUB_ID])->getClass(), [Hub::class, HubInterface::class]);
    }

    public function test_the_configured_and_the_default_hub_are_decorated_at_priority_minus_one(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter(RealtimeHubCompilerPass::HUB_NAME_PARAMETER, 'main');
        $container->setAlias(HubInterface::class, 'mercure.hub.default');
        $container->register(PublishableAwareHubCompilerPass::HUB_ID, PublishableAwareHub::class);

        (new PublishableAwareHubCompilerPass())->process($container);

        self::assertSame(['mercure.hub.main', null, -1], $container->getDefinition(PublishableAwareHubCompilerPass::HUB_ID)->getDecoratedService());
        self::assertSame(['mercure.hub.default', null, -1], $container->getDefinition(PublishableAwareHubCompilerPass::DEFAULT_HUB_ID)->getDecoratedService());
    }

    private static function bundleServices(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        (new PhpFileLoader($container, new FileLocator(__DIR__ . '/../../../src/Resources/config')))->load('services.php');

        return $container;
    }
}
