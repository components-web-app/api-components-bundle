<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\DependencyInjection;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;

class LazyServicesTest extends TestCase
{
    public function test_every_final_bundle_service_compiles_and_instantiates_as_a_lazy_service(): void
    {
        $configDirectory = __DIR__ . '/../../src/Resources/config';
        $bundle = new ContainerBuilder();
        $loader = new PhpFileLoader($bundle, new FileLocator($configDirectory));
        foreach (glob($configDirectory . '/services*.php') as $file) {
            $loader->load(basename($file));
        }

        $lazy = new ContainerBuilder();
        $expected = [];
        foreach ($bundle->getDefinitions() as $id => $definition) {
            $class = $definition->getClass() ?? $id;
            if ($definition->isAbstract() || $definition->getFactory() || !class_exists($class) || !new \ReflectionClass($class)->isFinal()) {
                continue;
            }
            $lazy->setDefinition($id, new Definition($class)->setLazy(true)->setPublic(true));
            $expected[$id] = $class;
        }
        self::assertGreaterThan(100, \count($expected));

        $lazy->compile();
        $containerClass = 'LazyServicesTestContainer' . bin2hex(random_bytes(8));
        eval(substr((string) new PhpDumper($lazy)->dump(['class' => $containerClass]), \strlen('<?php')));
        $container = new $containerClass();

        foreach ($expected as $id => $class) {
            $service = $container->get($id);
            self::assertInstanceOf($class, $service);
            $reflection = new \ReflectionClass($class);
            self::assertSame([] !== $reflection->getProperties(), $reflection->isUninitializedLazyObject($service), $id);
        }
    }
}
