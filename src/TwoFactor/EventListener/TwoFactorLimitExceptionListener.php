<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\TwoFactor\EventListener;

use Silverback\ApiComponentsBundle\TwoFactor\Exception\TwoFactorLimitException;
use Silverback\ApiComponentsBundle\TwoFactor\TwoFactorResponses;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;

final readonly class TwoFactorLimitExceptionListener
{
    public function onKernelException(ExceptionEvent $event): void
    {
        $exception = $event->getThrowable();
        while (!$exception instanceof TwoFactorLimitException && null !== $exception) {
            $exception = $exception->getPrevious();
        }
        if (null === $exception) {
            return;
        }
        $body = ['title' => 'An error occurred', 'status' => 429, 'detail' => $exception->getMessage(), 'reason' => $exception->reason];
        if (null !== $exception->until) {
            $body['until'] = $exception->until->format(\DATE_RFC3339);
        }
        $event->setResponse(TwoFactorResponses::private(new JsonResponse($body, 429, ['Content-Type' => 'application/problem+json'] + $exception->getHeaders())));
        $event->allowCustomResponseCode();
    }
}
