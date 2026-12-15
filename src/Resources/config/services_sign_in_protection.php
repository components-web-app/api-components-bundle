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

use Silverback\ApiComponentsBundle\Action\User\PasswordPolicyAction;
use Silverback\ApiComponentsBundle\Helper\Login\EmailRequestLimiter;
use Silverback\ApiComponentsBundle\Helper\Login\LoginAttemptCounter;
use Silverback\ApiComponentsBundle\Security\ClientAddressResolverInterface;
use Silverback\ApiComponentsBundle\Security\EventListener\LoginThrottleListener;
use Silverback\ApiComponentsBundle\Security\EventListener\UnknownUserTimingListener;
use Silverback\ApiComponentsBundle\Security\LoginFailureHandler;
use Silverback\ApiComponentsBundle\Validator\Constraints\PasswordPolicyValidator;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\Security\Http\Event\CheckPassportEvent;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use Symfony\Contracts\HttpClient\HttpClientInterface;

return static function (ContainerConfigurator $configurator) {
    $services = $configurator->services()->defaults()->autoconfigure(false);
    $id = 'silverback.api_components.security.';

    $services->set($id . 'breach_check_client', HttpClientInterface::class)
        ->factory([HttpClient::class, 'create'])
        ->args([PasswordPolicyValidator::REQUEST_OPTIONS]);
    $services->set($id . 'password_policy_validator', PasswordPolicyValidator::class)
        ->args([0, true, service($id . 'breach_check_client')->nullOnInvalid(), service('logger')->nullOnInvalid(), service('request_stack')])
        ->tag('validator.constraint_validator');
    $services->set($id . 'password_policy_action', PasswordPolicyAction::class)
        ->args([0, true])
        ->public()
        ->tag('controller.service_arguments');
    $services->alias(PasswordPolicyAction::class, $id . 'password_policy_action')->public();

    $services->set($id . 'login_attempt_counter', LoginAttemptCounter::class)
        ->args([service('silverback.api_components.security.attempt_counter'), service('clock'), service('logger')->nullOnInvalid()]);
    $services->set($id . 'login_throttle_listener', LoginThrottleListener::class)
        ->args([
            service($id . 'login_attempt_counter'),
            service(ClientAddressResolverInterface::SERVICE_ID),
            service('request_stack'),
            param('kernel.secret'),
            true,
            LoginThrottleListener::USER_LIMIT,
            LoginThrottleListener::NETWORK_LIMIT,
        ])
        ->tag('kernel.event_listener', ['event' => CheckPassportEvent::class, 'method' => 'onCheckPassport', 'priority' => 2080])
        ->tag('kernel.event_listener', ['event' => CheckPassportEvent::class, 'method' => 'onCheckPassportUser', 'priority' => 1024])
        ->tag('kernel.event_listener', ['event' => LoginSuccessEvent::class, 'method' => 'onLoginSuccess'])
        ->tag('kernel.event_listener', ['event' => LoginFailureEvent::class, 'method' => 'onLoginFailure']);
    $services->set($id . 'login_failure_handler', LoginFailureHandler::class)
        ->decorate('lexik_jwt_authentication.handler.authentication_failure')
        ->args([service('.inner')]);
    $services->set($id . 'email_request_limiter', EmailRequestLimiter::class)
        ->args([service($id . 'login_attempt_counter'), service(ClientAddressResolverInterface::SERVICE_ID), param('kernel.secret'), EmailRequestLimiter::LIMIT]);
    $services->set($id . 'unknown_user_timing_listener', UnknownUserTimingListener::class)
        ->args([service('security.password_hasher_factory'), ''])
        ->tag('kernel.event_listener', ['event' => LoginFailureEvent::class, 'method' => 'onLoginFailure']);
};
