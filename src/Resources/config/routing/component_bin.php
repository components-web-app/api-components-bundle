<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Routing\Loader\Configurator;

use Cwa\ApiBundle\Action\ComponentBin\ComponentBinAction;

return static function (RoutingConfigurator $routes): void {
    $routes->add(ComponentBinAction::ROUTE, ComponentBinAction::PATH)->methods(['GET'])->controller(ComponentBinAction::class)->defaults(['_format' => 'json']);
};
