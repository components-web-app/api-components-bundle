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

use Silverback\ApiComponentsBundle\Action\Privacy\PersonalDataExportAction;
use Silverback\ApiComponentsBundle\Action\Privacy\UserDeletionAction;
use Silverback\ApiComponentsBundle\Action\Session\SignOutEverywhereAction;
use Silverback\ApiComponentsBundle\Action\User\EmailAddressConfirmAction;
use Silverback\ApiComponentsBundle\Action\User\PasswordPolicyAction;
use Silverback\ApiComponentsBundle\Action\User\PasswordRequestAction;
use Silverback\ApiComponentsBundle\Action\User\ResendVerifyEmailAddressAction;
use Silverback\ApiComponentsBundle\Action\User\ResendVerifyNewEmailAddressAction;
use Silverback\ApiComponentsBundle\Action\User\VerifyEmailAddressAction;
use Silverback\ApiComponentsBundle\Security\Http\CrossSiteGuard;

return static function (RoutingConfigurator $routes): void {
    $routes
        ->add('api_components_login_check', '/login');

    $routes
        ->add('api_components_logout', '/logout');

    $routes
        ->add(PasswordPolicyAction::ROUTE, PasswordPolicyAction::PATH)
        ->methods(['GET'])
        ->controller(PasswordPolicyAction::class);

    $routes
        ->add(SignOutEverywhereAction::SELF_ROUTE, SignOutEverywhereAction::SELF_PATH)
        ->methods(['POST'])
        ->controller([SignOutEverywhereAction::class, 'self'])
        ->defaults(CrossSiteGuard::JSON_ONLY_ROUTE_DEFAULTS);

    $routes
        ->add(SignOutEverywhereAction::USER_ROUTE, SignOutEverywhereAction::USER_PATH)
        ->methods(['POST'])
        ->controller([SignOutEverywhereAction::class, 'user'])
        ->defaults(CrossSiteGuard::JSON_ONLY_ROUTE_DEFAULTS);

    $routes
        ->add(PersonalDataExportAction::SELF_ROUTE, PersonalDataExportAction::SELF_PATH)
        ->methods(['POST'])
        ->controller([PersonalDataExportAction::class, 'self'])
        ->defaults(CrossSiteGuard::JSON_ONLY_ROUTE_DEFAULTS);

    $routes
        ->add(PersonalDataExportAction::USER_ROUTE, PersonalDataExportAction::USER_PATH)
        ->methods(['POST'])
        ->controller([PersonalDataExportAction::class, 'user'])
        ->defaults(CrossSiteGuard::JSON_ONLY_ROUTE_DEFAULTS);

    $routes
        ->add('api_components_password_reset_request', '/password/reset/request/{username}')
        ->methods(['POST'])
        ->controller(PasswordRequestAction::class);

    $routes
        ->add('api_components_confirm_email', '/confirm-email/{username}/{emailAddress}/{token}')
        ->methods(['GET'])
        ->controller(EmailAddressConfirmAction::class);

    $routes
        ->add('api_components_verify_email', '/verify-email/{username}/{token}')
        ->methods(['GET'])
        ->controller(VerifyEmailAddressAction::class);

    $routes
        ->add('api_components_resend_email_verification', '/resend-verify-email/{username}')
        ->methods(['POST'])
        ->controller(ResendVerifyEmailAddressAction::class);

    $routes
        ->add('api_components_resend_new_email_verification', '/resend-verify-new-email/{username}')
        ->methods(['POST'])
        ->controller(ResendVerifyNewEmailAddressAction::class);

    $routes
        ->add(UserDeletionAction::SELF_ROUTE, UserDeletionAction::SELF_PATH)
        ->methods(['POST'])
        ->controller([UserDeletionAction::class, 'self'])
        ->defaults(CrossSiteGuard::JSON_ONLY_ROUTE_DEFAULTS);

    $routes
        ->add(UserDeletionAction::FORGET_ROUTE, UserDeletionAction::FORGET_PATH)
        ->methods(['POST'])
        ->controller([UserDeletionAction::class, 'forget'])
        ->defaults(CrossSiteGuard::JSON_ONLY_ROUTE_DEFAULTS);
};
