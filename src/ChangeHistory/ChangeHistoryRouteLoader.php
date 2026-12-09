<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\ChangeHistory;

use Silverback\ApiComponentsBundle\ChangeHistory\Action\ChangeHistoryAction;
use Symfony\Component\DependencyInjection\Config\ContainerParametersResource;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

final readonly class ChangeHistoryRouteLoader
{
    public const string ENABLED_PARAMETER = 'silverback.api_components.change_history.enabled';
    public const string LIST = 'api_components_change_history';
    public const string ENTRY = 'api_components_change_history_entry';
    public const string RESTORE = 'api_components_change_history_restore';
    public const string RESTORE_PREVIEW = 'api_components_change_history_restore_preview';
    public const string PATH = '/_/change_history_entries';

    private const array UUID = ['id' => '[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}'];

    public function __construct(private bool $isEnabled)
    {
    }

    public function load(): RouteCollection
    {
        $collection = new RouteCollection();
        $collection->addResource(new ContainerParametersResource([self::ENABLED_PARAMETER => $this->isEnabled]));
        if (!$this->isEnabled) {
            return $collection;
        }
        foreach ([
            self::LIST => ['GET', self::PATH, 'list', []],
            self::ENTRY => ['GET', self::PATH . '/{id}', 'read', self::UUID],
            self::RESTORE_PREVIEW => ['GET', self::PATH . '/{id}/restore', 'preview', self::UUID],
            self::RESTORE => ['POST', self::PATH . '/{id}/restore', 'restore', self::UUID],
        ] as $name => [$method, $path, $action, $requirements]) {
            $collection->add($name, new Route($path, ['_controller' => ChangeHistoryAction::class . '::' . $action, '_format' => 'json'], $requirements, methods: [$method]));
        }

        return $collection;
    }
}
