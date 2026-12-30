<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\EventListener\Idempotency;

use Cwa\ApiBundle\Exception\IdempotencyKeyException;
use Cwa\ApiBundle\Exception\IdempotentReplayException;
use Cwa\ApiBundle\Helper\Idempotency\IdempotencyKeys;
use Cwa\ApiBundle\Helper\Idempotency\IdempotencyReservation;
use Cwa\ApiBundle\Helper\SubRequest\SubRequestKernel;
use Doctrine\DBAL\Exception as DBALException;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final readonly class IdempotencyKeyListener
{
    private const array REQUEST_ONLY_SERVER_KEYS = [
        'CONTENT_TYPE',
        'CONTENT_LENGTH',
        'HTTP_CONTENT_TYPE',
        'HTTP_CONTENT_LENGTH',
        'HTTP_IF_MATCH',
        'HTTP_IF_NONE_MATCH',
        'HTTP_IF_MODIFIED_SINCE',
        'HTTP_IF_UNMODIFIED_SINCE',
        'HTTP_X_HTTP_METHOD_OVERRIDE',
        'HTTP_IDEMPOTENCY_KEY',
        'HTTP_X_CWA_CONTRIBUTORS',
    ];

    public function __construct(
        private IdempotencyKeys $keys,
        private SubRequestKernel $subRequestKernel,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function onKernelException(ExceptionEvent $event): void
    {
        $exception = $event->getThrowable();
        if ($exception instanceof IdempotentReplayException) {
            $event->setResponse($this->replay($event->getRequest(), $exception));
            $event->allowCustomResponseCode();

            return;
        }
        if (!$exception instanceof IdempotencyKeyException) {
            return;
        }
        $body = ['title' => 'An error occurred', 'status' => $exception->getStatusCode(), 'detail' => $exception->getMessage(), 'reason' => $exception->reason];
        if ([] !== $exception->first) {
            $body['idempotencyKey'] = $exception->first;
        }
        $response = new JsonResponse($body, $exception->getStatusCode(), ['Content-Type' => 'application/problem+json', ...$exception->getHeaders()]);
        self::markNeverStored($response);
        $event->setResponse($response);
        $event->allowCustomResponseCode();
    }

    public function onKernelResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $reservation = $event->getRequest()->attributes->get(IdempotencyKeys::REQUEST_ATTRIBUTE);
        if (!$reservation instanceof IdempotencyReservation) {
            return;
        }
        if (!$reservation->completed) {
            $this->keys->release($reservation);

            return;
        }
        if (null !== $reservation->version) {
            $event->getResponse()->headers->set(IdempotencyKeys::VERSION_HEADER, (string) $reservation->version);
        }
    }

    public function onLateKernelResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $reservation = $event->getRequest()->attributes->get(IdempotencyKeys::REQUEST_ATTRIBUTE);
        if (!$reservation instanceof IdempotencyReservation) {
            return;
        }
        try {
            $this->keys->recordResponse($reservation, $event->getResponse());
        } catch (DBALException $exception) {
            $this->logger?->error('The response to a request with an idempotency key could not be recorded: {message}', ['message' => $exception->getMessage(), 'exception' => $exception]);
        }
    }

    private function replay(Request $request, IdempotentReplayException $exception): Response
    {
        $first = $exception->first;
        $status = $first->responseStatus ?? Response::HTTP_OK;
        $response = new Response('', $status);
        if (null !== $first->responseBody) {
            $response = new Response($first->responseBody, $status, $first->responseHeaders ?? []);
        } elseif (null !== $first->resource && Response::HTTP_NO_CONTENT !== $status) {
            try {
                $response = $this->subRequestKernel->handle($this->resourceRequest($request, $first->resource));
                $response->setStatusCode($status);
            } catch (HttpExceptionInterface) {
            }
        }
        $response->headers->set(IdempotencyKeys::REPLAYED_HEADER, 'true');
        if (null !== $first->version) {
            $response->headers->set(IdempotencyKeys::VERSION_HEADER, (string) $first->version);
        }
        self::markNeverStored($response);

        return $response;
    }

    private function resourceRequest(Request $request, string $iri): Request
    {
        $server = $request->server->all();
        foreach (self::REQUEST_ONLY_SERVER_KEYS as $key) {
            unset($server[$key]);
        }

        return Request::create($iri, Request::METHOD_GET, [], $request->cookies->all(), [], $server);
    }

    private static function markNeverStored(Response $response): void
    {
        $response->setPrivate();
        $response->headers->removeCacheControlDirective('s-maxage');
        $response->headers->addCacheControlDirective('no-store');
    }
}
