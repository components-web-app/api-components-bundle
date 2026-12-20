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
use Cwa\ApiBundle\Action\AuditLog\AuditLogExportAction;
use Cwa\ApiBundle\Security\Http\CrossSiteGuard;

return static function (RoutingConfigurator $routes): void {
    $routes->add(AuditLogAction::ROUTE, AuditLogAction::PATH)->methods(['GET'])->controller(AuditLogAction::class)->defaults(['_format' => 'json']);
    $routes->add(AuditLogExportAction::ROUTE, AuditLogExportAction::PATH)->methods(['POST'])->controller(AuditLogExportAction::class)->defaults(['_format' => 'json'] + CrossSiteGuard::JSON_ONLY_ROUTE_DEFAULTS);
    $routes->add(AuditLogCountsAction::ROUTE, AuditLogCountsAction::PATH)->methods(['GET'])->controller(AuditLogCountsAction::class)->defaults(['_format' => 'json']);
};
