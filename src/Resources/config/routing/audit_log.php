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

use Cwa\ApiBundle\Action\AuditLog\AuditLogAction;
use Cwa\ApiBundle\Action\AuditLog\AuditLogCountsAction;

return static function (RoutingConfigurator $routes): void {
    $routes->add(AuditLogAction::ROUTE, AuditLogAction::PATH)->methods(['GET'])->controller(AuditLogAction::class)->defaults(['_format' => 'json']);
    $routes->add(AuditLogCountsAction::ROUTE, AuditLogCountsAction::PATH)->methods(['GET'])->controller(AuditLogCountsAction::class)->defaults(['_format' => 'json']);
};
