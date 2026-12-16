<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Cwa\ApiBundle\Action\User\PasswordPolicyAction;
use Cwa\ApiBundle\Helper\Login\EmailRequestLimiter;
use Cwa\ApiBundle\Security\ClientAddressResolverInterface;
use Cwa\ApiBundle\Security\EventListener\LoginThrottleListener;
use Cwa\ApiBundle\Security\EventListener\UnknownUserTimingListener;
use Cwa\ApiBundle\Security\LoginFailureHandler;
use Cwa\ApiBundle\Validator\Constraints\PasswordPolicyValidator;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\Security\Http\Event\CheckPassportEvent;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use Symfony\Contracts\HttpClient\HttpClientInterface;

return static function (ContainerConfigurator $configurator) {
    $services = $configurator->services()->defaults()->autoconfigure(false);
    $id = 'cwa_api.security.';

    $services->set($id . 'breach_check_client', HttpClientInterface::class)
        ->factory([HttpClient::class, 'create'])
        ->args([PasswordPolicyValidator::REQUEST_OPTIONS]);
    $services->set($id . 'password_policy_validator', PasswordPolicyValidator::class)
        ->args([
            '$minLength' => abstract_arg('user.password_policy.min_length'),
            '$notCompromised' => abstract_arg('user.password_policy.not_compromised'),
            '$httpClient' => service($id . 'breach_check_client')->nullOnInvalid(),
            '$logger' => service('logger')->nullOnInvalid(),
            '$requestStack' => service('request_stack'),
        ])
        ->tag('validator.constraint_validator');
    $services->set($id . 'password_policy_action', PasswordPolicyAction::class)
        ->args([
            '$minLength' => abstract_arg('user.password_policy.min_length'),
            '$notCompromised' => abstract_arg('user.password_policy.not_compromised'),
        ])
        ->public()
        ->tag('controller.service_arguments');
    $services->alias(PasswordPolicyAction::class, $id . 'password_policy_action')->public();

    $services->set($id . 'login_throttle_listener', LoginThrottleListener::class)
        ->args([
            '$limiter' => service($id . 'attempt_limiter'),
            '$addresses' => service(ClientAddressResolverInterface::SERVICE_ID),
            '$requestStack' => service('request_stack'),
            '$secret' => param('kernel.secret'),
            '$enabled' => abstract_arg('user.login_throttling.enabled'),
            '$userLimit' => abstract_arg('user.login_throttling.user_limit'),
            '$networkLimit' => abstract_arg('user.login_throttling.network_limit'),
        ])
        ->tag('kernel.event_listener', ['event' => CheckPassportEvent::class, 'method' => 'onCheckPassport', 'priority' => 2080])
        ->tag('kernel.event_listener', ['event' => CheckPassportEvent::class, 'method' => 'onCheckPassportUser', 'priority' => 1024])
        ->tag('kernel.event_listener', ['event' => LoginSuccessEvent::class, 'method' => 'onLoginSuccess'])
        ->tag('kernel.event_listener', ['event' => LoginFailureEvent::class, 'method' => 'onLoginFailure']);
    $services->set($id . 'login_failure_handler', LoginFailureHandler::class)
        ->decorate('lexik_jwt_authentication.handler.authentication_failure')
        ->args([service('.inner')]);
    $services->set($id . 'email_request_limiter', EmailRequestLimiter::class)
        ->args([
            '$limiter' => service($id . 'attempt_limiter'),
            '$addresses' => service(ClientAddressResolverInterface::SERVICE_ID),
            '$secret' => param('kernel.secret'),
            '$limit' => abstract_arg('user.email_request_limit.network_limit'),
        ]);
    $services->set($id . 'unknown_user_timing_listener', UnknownUserTimingListener::class)
        ->args(['$hasherFactory' => service('security.password_hasher_factory'), '$userClass' => abstract_arg('user.class_name')])
        ->tag('kernel.event_listener', ['event' => LoginFailureEvent::class, 'method' => 'onLoginFailure']);
};
