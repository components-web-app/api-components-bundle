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

use Silverback\ApiComponentsBundle\Action\TwoFactor\ConfirmTotpAction;
use Silverback\ApiComponentsBundle\Action\TwoFactor\DeletePasskeyAction;
use Silverback\ApiComponentsBundle\Action\TwoFactor\DisableAction;
use Silverback\ApiComponentsBundle\Action\TwoFactor\PasskeyCreationOptionsAction;
use Silverback\ApiComponentsBundle\Action\TwoFactor\RecoveryCodesAction;
use Silverback\ApiComponentsBundle\Action\TwoFactor\RegisterPasskeyAction;
use Silverback\ApiComponentsBundle\Action\TwoFactor\ResetAction;
use Silverback\ApiComponentsBundle\Action\TwoFactor\SignInAction;
use Silverback\ApiComponentsBundle\Action\TwoFactor\SkipSetupAction;
use Silverback\ApiComponentsBundle\Action\TwoFactor\StartTotpAction;
use Silverback\ApiComponentsBundle\Action\TwoFactor\StatusAction;

return static function (RoutingConfigurator $routes): void {
    $routes->add('api_components_two_factor_verify', '/2fa/verify')->methods(['POST'])->controller([SignInAction::class, 'verify']);
    $routes->add('api_components_two_factor_passkey_options', '/2fa/passkey_options')->methods(['POST'])->controller([SignInAction::class, 'passkeyOptions']);
    $routes->add('api_components_two_factor_status', '/2fa')->methods(['GET'])->controller(StatusAction::class);
    $routes->add('api_components_two_factor_skip', '/2fa/skip')->methods(['POST'])->controller(SkipSetupAction::class);
    $routes->add('api_components_two_factor_totp', '/2fa/totp')->methods(['POST'])->controller(StartTotpAction::class);
    $routes->add('api_components_two_factor_totp_confirm', '/2fa/totp/confirm')->methods(['POST'])->controller(ConfirmTotpAction::class);
    $routes->add('api_components_two_factor_disable', '/2fa/disable')->methods(['POST'])->controller(DisableAction::class);
    $routes->add('api_components_two_factor_recovery_codes', '/2fa/recovery_codes')->methods(['POST'])->controller(RecoveryCodesAction::class);
    $routes->add('api_components_two_factor_passkey_creation_options', '/2fa/passkeys/options')->methods(['POST'])->controller(PasskeyCreationOptionsAction::class);
    $routes->add('api_components_two_factor_passkeys', '/2fa/passkeys')->methods(['POST'])->controller(RegisterPasskeyAction::class);
    $routes->add('api_components_two_factor_passkey_delete', '/2fa/passkeys/{id}/delete')->methods(['POST'])->controller(DeletePasskeyAction::class);
    $routes->add('api_components_two_factor_reset', '/2fa/reset/{id}')->methods(['POST'])->controller(ResetAction::class);
};
