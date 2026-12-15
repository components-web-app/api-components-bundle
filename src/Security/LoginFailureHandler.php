<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Security;

use Silverback\ApiComponentsBundle\Exception\AttemptLimitException;
use Silverback\ApiComponentsBundle\Exception\LoginThrottledException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\TooManyLoginAttemptsAuthenticationException;
use Symfony\Component\Security\Http\Authentication\AuthenticationFailureHandlerInterface;

final readonly class LoginFailureHandler implements AuthenticationFailureHandlerInterface
{
    public const string REASON = AttemptLimitException::TOO_MANY_ATTEMPTS;

    public function __construct(private AuthenticationFailureHandlerInterface $inner)
    {
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        $throttle = $exception;
        while (null !== $throttle && !$throttle instanceof TooManyLoginAttemptsAuthenticationException) {
            $throttle = $throttle->getPrevious();
        }
        if (null === $throttle) {
            return $this->inner->onAuthenticationFailure($request, $exception);
        }
        $retryAfter = $throttle instanceof LoginThrottledException ? $throttle->retryAfter : 60 * (int) ($throttle->getMessageData()['%minutes%'] ?? 1);
        $response = new JsonResponse(
            ['title' => 'An error occurred', 'status' => 429, 'detail' => 'Too many sign-in attempts. Try again later.', 'reason' => self::REASON],
            Response::HTTP_TOO_MANY_REQUESTS,
            ['Content-Type' => 'application/problem+json', 'Retry-After' => (string) $retryAfter],
        );
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }
}
