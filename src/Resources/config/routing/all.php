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

return static function (RoutingConfigurator $routes): void {
    $routes->import('@CwaApiBundle/Resources/config/routing/security.php');
    $routes->import('@CwaApiBundle/Resources/config/routing/health.php');
    $routes->import('@CwaApiBundle/Resources/config/routing/two_factor.php');
    $routes->import('@CwaApiBundle/Resources/config/routing/audit_log.php');
    $routes->import('@CwaApiBundle/Resources/config/routing/sso.php');
    $routes->import('@CwaApiBundle/Resources/config/routing/assistant_sign_in.php');
    $routes->import('@CwaApiBundle/Resources/config/routing/change_history.php');
    $routes->import('@CwaApiBundle/Resources/config/routing/component_bin.php');
};
