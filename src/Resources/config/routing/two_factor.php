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

use Silverback\ApiComponentsBundle\Action\TwoFactor\ManageAction;
use Silverback\ApiComponentsBundle\Action\TwoFactor\ResetAction;
use Silverback\ApiComponentsBundle\Action\TwoFactor\SignInAction;
use Silverback\ApiComponentsBundle\Security\Http\CrossSiteGuard;

return static function (RoutingConfigurator $routes): void {
    $routes->add('api_components_two_factor_verify', '/2fa/verify')->methods(['POST'])->controller([SignInAction::class, 'verify'])->defaults(CrossSiteGuard::JSON_ONLY_ROUTE_DEFAULTS);
    $routes->add('api_components_two_factor_passkey_options', '/2fa/passkey_options')->methods(['POST'])->controller([SignInAction::class, 'passkeyOptions'])->defaults(CrossSiteGuard::JSON_ONLY_ROUTE_DEFAULTS);
    $routes->add('api_components_two_factor_status', '/2fa')->methods(['GET'])->controller([ManageAction::class, 'status']);
    $routes->add('api_components_two_factor_skip', '/2fa/skip')->methods(['POST'])->controller([ManageAction::class, 'skip'])->defaults(CrossSiteGuard::JSON_ONLY_ROUTE_DEFAULTS);
    $routes->add('api_components_two_factor_totp', '/2fa/totp')->methods(['POST'])->controller([ManageAction::class, 'startTotp'])->defaults(CrossSiteGuard::JSON_ONLY_ROUTE_DEFAULTS);
    $routes->add('api_components_two_factor_totp_confirm', '/2fa/totp/confirm')->methods(['POST'])->controller([ManageAction::class, 'confirmTotp'])->defaults(CrossSiteGuard::JSON_ONLY_ROUTE_DEFAULTS);
    $routes->add('api_components_two_factor_disable', '/2fa/disable')->methods(['POST'])->controller([ManageAction::class, 'disable'])->defaults(CrossSiteGuard::JSON_ONLY_ROUTE_DEFAULTS);
    $routes->add('api_components_two_factor_recovery_codes', '/2fa/recovery_codes')->methods(['POST'])->controller([ManageAction::class, 'recoveryCodes'])->defaults(CrossSiteGuard::JSON_ONLY_ROUTE_DEFAULTS);
    $routes->add('api_components_two_factor_passkey_creation_options', '/2fa/passkeys/options')->methods(['POST'])->controller([ManageAction::class, 'passkeyCreationOptions'])->defaults(CrossSiteGuard::JSON_ONLY_ROUTE_DEFAULTS);
    $routes->add('api_components_two_factor_passkeys', '/2fa/passkeys')->methods(['POST'])->controller([ManageAction::class, 'registerPasskey'])->defaults(CrossSiteGuard::JSON_ONLY_ROUTE_DEFAULTS);
    $routes->add('api_components_two_factor_passkey_delete', '/2fa/passkeys/{id}/delete')->methods(['POST'])->controller([ManageAction::class, 'deletePasskey'])->defaults(CrossSiteGuard::JSON_ONLY_ROUTE_DEFAULTS);
    $routes->add('api_components_two_factor_reset', '/2fa/reset/{id}')->methods(['POST'])->controller(ResetAction::class)->defaults(CrossSiteGuard::JSON_ONLY_ROUTE_DEFAULTS);
};
