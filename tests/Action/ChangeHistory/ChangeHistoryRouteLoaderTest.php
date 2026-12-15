<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Action\ChangeHistory;

use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Action\ChangeHistory\ChangeHistoryAction;
use Silverback\ApiComponentsBundle\Action\ChangeHistory\ChangeHistoryRouteLoader;
use Symfony\Component\DependencyInjection\Config\ContainerParametersResource;

final class ChangeHistoryRouteLoaderTest extends TestCase
{
    public function test_no_route_is_loaded_when_the_history_is_off(): void
    {
        $collection = new ChangeHistoryRouteLoader(false)->load();

        self::assertSame([], $collection->all());
        self::assertEquals([new ContainerParametersResource([ChangeHistoryRouteLoader::ENABLED_PARAMETER => false])], $collection->getResources());
    }

    public function test_the_list_an_entry_and_its_restore_and_preview_are_routed_when_the_history_is_on(): void
    {
        $collection = new ChangeHistoryRouteLoader(true)->load();
        $routes = [];
        foreach ($collection->all() as $name => $route) {
            $routes[$name] = [$route->getMethods(), $route->getPath(), $route->getDefaults(), $route->getRequirements()];
        }
        $uuid = ['id' => '[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}'];

        self::assertSame([
            ChangeHistoryRouteLoader::LIST => [['GET'], '/_/change_history_entries', ['_controller' => ChangeHistoryAction::class . '::list', '_format' => 'json'], []],
            ChangeHistoryRouteLoader::ENTRY => [['GET'], '/_/change_history_entries/{id}', ['_controller' => ChangeHistoryAction::class . '::read', '_format' => 'json'], $uuid],
            ChangeHistoryRouteLoader::RESTORE_PREVIEW => [['GET'], '/_/change_history_entries/{id}/restore', ['_controller' => ChangeHistoryAction::class . '::preview', '_format' => 'json'], $uuid],
            ChangeHistoryRouteLoader::RESTORE => [['POST'], '/_/change_history_entries/{id}/restore', ['_controller' => ChangeHistoryAction::class . '::restore', '_format' => 'json'], $uuid],
        ], $routes);
        self::assertEquals([new ContainerParametersResource([ChangeHistoryRouteLoader::ENABLED_PARAMETER => true])], $collection->getResources());
    }
}
