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

use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\DataCollector\CwaCollectorData;
use Silverback\ApiComponentsBundle\DataCollector\CwaDataCollector;
use Silverback\ApiComponentsBundle\DependencyInjection\CompilerPass\DataCollectorCompilerPass;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\Compiler\ResolveInvalidReferencesPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\DependencyInjection\Reference;

class DataCollectorCompilerPassTest extends TestCase
{
    private const array COLLECTOR_IDS = [
        'silverback.api_components.data_collector.data',
        CwaCollectorData::class,
        'silverback.api_components.data_collector',
        CwaDataCollector::class,
    ];

    public function test_a_container_without_the_profiler_has_no_collector_and_no_reference_to_its_data(): void
    {
        $container = $this->bundleContainer();
        self::assertNotSame([], $this->servicesReferencingTheCollectorData($container));

        (new DataCollectorCompilerPass())->process($container);
        (new ResolveInvalidReferencesPass())->process($container);

        foreach (self::COLLECTOR_IDS as $id) {
            self::assertFalse($container->has($id), $id);
        }
        self::assertSame([], $this->servicesReferencingTheCollectorData($container));
    }

    public function test_a_container_with_the_profiler_keeps_the_collector_and_every_reference_to_its_data(): void
    {
        $container = $this->bundleContainer();
        $container->setDefinition('profiler', new Definition(\stdClass::class));
        $referencing = $this->servicesReferencingTheCollectorData($container);

        (new DataCollectorCompilerPass())->process($container);
        (new ResolveInvalidReferencesPass())->process($container);

        foreach (self::COLLECTOR_IDS as $id) {
            self::assertTrue($container->has($id), $id);
        }
        self::assertSame($referencing, $this->servicesReferencingTheCollectorData($container));
    }

    private function bundleContainer(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $loader = new PhpFileLoader($container, new FileLocator(__DIR__ . '/../../../src/Resources/config'));
        foreach (glob(__DIR__ . '/../../../src/Resources/config/services*.php') ?: [] as $file) {
            $loader->load(basename($file));
        }

        return $container;
    }

    /**
     * @return list<string>
     */
    private function servicesReferencingTheCollectorData(ContainerBuilder $container): array
    {
        $ids = [];
        foreach ($container->getDefinitions() as $id => $definition) {
            if (\in_array($id, self::COLLECTOR_IDS, true)) {
                continue;
            }
            if ($this->referencesTheCollectorData([$definition->getArguments(), $definition->getProperties(), $definition->getMethodCalls()])) {
                $ids[] = $id;
            }
        }
        sort($ids);

        return $ids;
    }

    private function referencesTheCollectorData(mixed $value): bool
    {
        if ($value instanceof Reference) {
            return \in_array((string) $value, self::COLLECTOR_IDS, true);
        }
        if (\is_array($value)) {
            foreach ($value as $item) {
                if ($this->referencesTheCollectorData($item)) {
                    return true;
                }
            }
        }

        return false;
    }
}
