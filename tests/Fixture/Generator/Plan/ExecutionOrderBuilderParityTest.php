<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Fixture\Generator\Plan;

use ApiPlatform\Metadata\IriConverterInterface;
use Doctrine\Persistence\ObjectManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractPageData;
use Silverback\ApiComponentsBundle\Entity\Core\Route;
use Silverback\ApiComponentsBundle\Fixture\CwaFixtureBuilder;
use Silverback\ApiComponentsBundle\Fixture\Generator\Plan\ExecutionOrder;
use Silverback\ApiComponentsBundle\Fixture\Generator\Plan\MethodKind;
use Silverback\ApiComponentsBundle\Fixture\Generator\Plan\MethodPlan;
use Silverback\ApiComponentsBundle\Helper\Route\RouteGeneratorInterface;
use Silverback\ApiComponentsBundle\Helper\Timestamped\TimestampedDataPersister;

class ExecutionOrderBuilderParityTest extends TestCase
{
    /**
     * @return iterable<string, array{list<array{0: MethodKind, 1: string, 2?: list<mixed>}>}>
     */
    public static function scaffolds(): iterable
    {
        yield 'pages and page data at the top level with children' => [[
            [MethodKind::Page, 'page', [[MethodKind::Page, 'pageChild']]],
            [MethodKind::PageData, 'pageData', [[MethodKind::PageData, 'pageDataChild', [[MethodKind::Page, 'grandchild']]]]],
        ]];
        yield 'a page under a page runs in the next pass' => [[
            [MethodKind::Page, 'first', [[MethodKind::Page, 'firstChild', [[MethodKind::Page, 'firstGrandchild']]]]],
            [MethodKind::Page, 'second', [[MethodKind::Page, 'secondChild']]],
        ]];
        yield 'page data declared under a page joins the page data of the next pass' => [[
            [MethodKind::PageData, 'topData', [[MethodKind::Page, 'dataPage', [[MethodKind::PageData, 'deepData']]]]],
            [MethodKind::Page, 'topPage', [[MethodKind::PageData, 'pageData', [[MethodKind::Page, 'leaf']]], [MethodKind::Page, 'sibling']]],
        ]];
        yield 'several children of one parent and a parent with none' => [[
            [MethodKind::Page, 'plain'],
            [MethodKind::PageData, 'data', [[MethodKind::Page, 'a'], [MethodKind::PageData, 'b'], [MethodKind::Page, 'c', [[MethodKind::Page, 'd']]]]],
        ]];
    }

    /**
     * @param list<array{0: MethodKind, 1: string, 2?: list<mixed>}> $scaffold
     */
    #[DataProvider('scaffolds')]
    public function test_the_generator_orders_methods_as_the_builder_runs_them(array $scaffold): void
    {
        $order = new ExecutionOrder(array_map($this->method(...), $scaffold));
        $planned = array_map(static fn (MethodPlan $method): string => $method->name, $order->methods);

        $ran = [];
        $builder = $this->builder();
        $builder->layout('main', 'Primary');
        foreach ($scaffold as $node) {
            $this->declare($builder, $node, $ran);
        }
        $builder->flush();

        self::assertSame($planned, $ran);
    }

    /**
     * @param array{0: MethodKind, 1: string, 2?: list<mixed>} $node
     */
    private function method(array $node): MethodPlan
    {
        $method = new MethodPlan($node[0], $node[1]);
        $method->children = array_map($this->method(...), $node[2] ?? []);

        return $method;
    }

    /**
     * @param array{0: MethodKind, 1: string, 2?: list<mixed>} $node
     * @param list<string>                                     $ran
     */
    private function declare(CwaFixtureBuilder $builder, array $node, array &$ran): void
    {
        $ran[] = $node[1];
        if (MethodKind::PageData === $node[0]) {
            $pageData = new class extends AbstractPageData {};
            $pageData->setTitle($node[1]);
            $declared = $builder->pageData($pageData);
        } else {
            $declared = $builder->page($node[1], 'Template', layout: 'main')->title($node[1]);
        }
        foreach ($node[2] ?? [] as $child) {
            $declared->nested(function (CwaFixtureBuilder $nested) use ($child, &$ran): void {
                $this->declare($nested, $child, $ran);
            });
        }
    }

    private function builder(): CwaFixtureBuilder
    {
        $routes = $this->createStub(RouteGeneratorInterface::class);
        $routes->method('create')->willReturnCallback(static function (object $entity): Route {
            $route = new Route();
            $route->setPath('/' . spl_object_id($entity));
            $route->setName((string) spl_object_id($entity));
            $entity->setRoute($route);

            return $route;
        });
        $builder = new CwaFixtureBuilder($this->createStub(TimestampedDataPersister::class), $routes, $this->createStub(IriConverterInterface::class));
        $builder->withManager($this->createStub(ObjectManager::class));

        return $builder;
    }
}
