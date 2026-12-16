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

use Cwa\ApiBundle\Action\TwoFactor\ConfirmTotpAction;
use Cwa\ApiBundle\Action\TwoFactor\DeletePasskeyAction;
use Cwa\ApiBundle\Action\TwoFactor\DisableAction;
use Cwa\ApiBundle\Action\TwoFactor\PasskeyCreationOptionsAction;
use Cwa\ApiBundle\Action\TwoFactor\RecoveryCodesAction;
use Cwa\ApiBundle\Action\TwoFactor\RegisterPasskeyAction;
use Cwa\ApiBundle\Action\TwoFactor\ResetAction;
use Cwa\ApiBundle\Action\TwoFactor\SignInAction;
use Cwa\ApiBundle\Action\TwoFactor\SkipSetupAction;
use Cwa\ApiBundle\Action\TwoFactor\StartTotpAction;
use Cwa\ApiBundle\Action\TwoFactor\StatusAction;
use Cwa\ApiBundle\Security\Http\CrossSiteGuard;

return static function (RoutingConfigurator $routes): void {
    $routes->add('api_components_two_factor_verify', '/2fa/verify')->methods(['POST'])->controller([SignInAction::class, 'verify'])->defaults(CrossSiteGuard::JSON_ONLY_ROUTE_DEFAULTS);
    $routes->add('api_components_two_factor_passkey_options', '/2fa/passkey_options')->methods(['POST'])->controller([SignInAction::class, 'passkeyOptions'])->defaults(CrossSiteGuard::JSON_ONLY_ROUTE_DEFAULTS);
    $routes->add('api_components_two_factor_status', '/2fa')->methods(['GET'])->controller(StatusAction::class);
    $routes->add('api_components_two_factor_skip', '/2fa/skip')->methods(['POST'])->controller(SkipSetupAction::class)->defaults(CrossSiteGuard::JSON_ONLY_ROUTE_DEFAULTS);
    $routes->add('api_components_two_factor_totp', '/2fa/totp')->methods(['POST'])->controller(StartTotpAction::class)->defaults(CrossSiteGuard::JSON_ONLY_ROUTE_DEFAULTS);
    $routes->add('api_components_two_factor_totp_confirm', '/2fa/totp/confirm')->methods(['POST'])->controller(ConfirmTotpAction::class)->defaults(CrossSiteGuard::JSON_ONLY_ROUTE_DEFAULTS);
    $routes->add('api_components_two_factor_disable', '/2fa/disable')->methods(['POST'])->controller(DisableAction::class)->defaults(CrossSiteGuard::JSON_ONLY_ROUTE_DEFAULTS);
    $routes->add('api_components_two_factor_recovery_codes', '/2fa/recovery_codes')->methods(['POST'])->controller(RecoveryCodesAction::class)->defaults(CrossSiteGuard::JSON_ONLY_ROUTE_DEFAULTS);
    $routes->add('api_components_two_factor_passkey_creation_options', '/2fa/passkeys/options')->methods(['POST'])->controller(PasskeyCreationOptionsAction::class)->defaults(CrossSiteGuard::JSON_ONLY_ROUTE_DEFAULTS);
    $routes->add('api_components_two_factor_passkeys', '/2fa/passkeys')->methods(['POST'])->controller(RegisterPasskeyAction::class)->defaults(CrossSiteGuard::JSON_ONLY_ROUTE_DEFAULTS);
    $routes->add('api_components_two_factor_passkey_delete', '/2fa/passkeys/{id}/delete')->methods(['POST'])->controller(DeletePasskeyAction::class)->defaults(CrossSiteGuard::JSON_ONLY_ROUTE_DEFAULTS);
    $routes->add('api_components_two_factor_reset', '/2fa/reset/{id}')->methods(['POST'])->controller(ResetAction::class)->defaults(CrossSiteGuard::JSON_ONLY_ROUTE_DEFAULTS);
};
