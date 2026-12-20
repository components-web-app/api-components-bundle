<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\EventListener\Api;

use Cwa\ApiBundle\Exception\ComponentBinException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;

final readonly class ComponentBinExceptionListener
{
    public function onKernelException(ExceptionEvent $event): void
    {
        $exception = $event->getThrowable();
        if (!$exception instanceof ComponentBinException) {
            return;
        }
        $status = $exception->getStatusCode();
        $response = new JsonResponse(['title' => 'An error occurred', 'status' => $status, 'detail' => $exception->getMessage(), 'reason' => $exception->reason], $status, ['Content-Type' => 'application/problem+json']);
        $response->headers->set('Cache-Control', 'private, no-store');
        $event->setResponse($response);
        $event->allowCustomResponseCode();
    }
}
