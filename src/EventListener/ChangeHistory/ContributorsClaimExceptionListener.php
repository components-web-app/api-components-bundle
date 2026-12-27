<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\EventListener\ChangeHistory;

use Cwa\ApiBundle\Exception\ContributorsClaimRefusedException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;

final readonly class ContributorsClaimExceptionListener
{
    public function onKernelException(ExceptionEvent $event): void
    {
        $exception = $event->getThrowable();
        if (!$exception instanceof ContributorsClaimRefusedException) {
            return;
        }
        $response = new JsonResponse(['title' => 'An error occurred', 'status' => 400, 'detail' => $exception->getMessage(), 'reason' => ContributorsClaimRefusedException::REASON], 400, ['Content-Type' => 'application/problem+json']);
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');
        $event->setResponse($response);
        $event->allowCustomResponseCode();
    }
}
