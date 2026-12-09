<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\EventListener\Api;

use Silverback\ApiComponentsBundle\Exception\PublishPermissionRequiredException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;

final readonly class PublishPermissionExceptionListener
{
    public function onKernelException(ExceptionEvent $event): void
    {
        $exception = $event->getThrowable();
        while (!$exception instanceof PublishPermissionRequiredException && null !== $exception) {
            $exception = $exception->getPrevious();
        }
        if (null === $exception) {
            return;
        }
        $response = new JsonResponse(['title' => 'An error occurred', 'status' => 403, 'detail' => $exception->getMessage(), 'reason' => $exception->reason], 403, ['Content-Type' => 'application/problem+json']);
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');
        $event->setResponse($response);
        $event->allowCustomResponseCode();
    }
}
