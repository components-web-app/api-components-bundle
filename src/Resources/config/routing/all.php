<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Routing\Loader\Configurator;

return static function (RoutingConfigurator $routes): void {
    $routes->import('@SilverbackApiComponentsBundle/Resources/config/routing/security.php');
    $routes->import('@SilverbackApiComponentsBundle/Resources/config/routing/health.php');
    $routes->import('@SilverbackApiComponentsBundle/Resources/config/routing/two_factor.php');
    $routes->import('@SilverbackApiComponentsBundle/Resources/config/routing/audit_log.php');
    $routes->import('@SilverbackApiComponentsBundle/Resources/config/routing/sso.php');
    $routes->import('@SilverbackApiComponentsBundle/Resources/config/routing/assistant_sign_in.php');
    $routes->import('@SilverbackApiComponentsBundle/Resources/config/routing/change_history.php');
};
