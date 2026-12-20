<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Mcp;

use ApiPlatform\Metadata\Exception\HttpExceptionInterface as ApiPlatformHttpExceptionInterface;
use ApiPlatform\Validator\Exception\ValidationException;
use Cwa\ApiBundle\Helper\SubRequest\EntityManagers;
use Cwa\ApiBundle\Helper\SubRequest\SubRequestKernel;
use Cwa\ApiBundle\Helper\SubRequest\SubRequests;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\Exception\AuthenticationException;

final readonly class ContentApi
{
    /**
     * @param array<class-string, int> $exceptionToStatus
     */
    public function __construct(
        private SubRequestKernel $subRequestKernel,
        private RequestStack $requestStack,
        private ManagerRegistry $registry,
        private array $exceptionToStatus,
    ) {
    }

    /**
     * @param array<string, string|int> $query
     */
    public function get(string $iri, array $query = []): ToolResponse
    {
        return $this->send(Request::METHOD_GET, $iri, $query);
    }

    /**
     * @param array<string, mixed> $body
     */
    public function post(string $iri, array $body): ToolResponse
    {
        return $this->send(Request::METHOD_POST, $iri, [], 'application/ld+json', $body);
    }

    /**
     * @param array<string, mixed> $body
     */
    public function patch(string $iri, array $body, ?int $version = null): ToolResponse
    {
        return $this->send(Request::METHOD_PATCH, $iri, [], 'application/merge-patch+json', $body, null === $version ? [] : ['HTTP_IF_MATCH' => \sprintf('"%d"', $version)]);
    }

    /**
     * @param array<string, string|int> $query
     * @param array<string, mixed>      $body
     * @param array<string, string>     $server
     */
    private function send(string $method, string $iri, array $query, ?string $contentType = null, array $body = [], array $server = []): ToolResponse
    {
        $request = SubRequests::json($this->requestStack->getMainRequest(), $method, $iri . ([] === $query ? '' : '?' . http_build_query($query)), $contentType, $body, $server);
        ToolRequest::mark($this->requestStack->getMainRequest(), $request);

        try {
            $response = new ToolResponse($this->subRequestKernel->handle($request));
            $refusedListing = ToolRequest::getRefusedListing($request);

            return null === $refusedListing ? $response : $response->withNote(\sprintf('The listing of %s was refused: assistants can only read site content.', $refusedListing));
        } catch (\Throwable $exception) {
            $status = $this->status($exception);
            if (null === $status || $status >= 500) {
                throw $exception;
            }

            throw new ToolRefusedException($this->message($exception), $status, $iri);
        } finally {
            EntityManagers::clear($this->registry);
        }
    }

    private function status(\Throwable $exception): ?int
    {
        if ($exception instanceof HttpExceptionInterface || $exception instanceof ApiPlatformHttpExceptionInterface) {
            return $exception->getStatusCode();
        }
        if ($exception instanceof AccessDeniedException || $exception instanceof AuthenticationException) {
            return Response::HTTP_FORBIDDEN;
        }
        foreach ($this->exceptionToStatus as $class => $status) {
            if ($exception instanceof $class) {
                return $status;
            }
        }

        return null;
    }

    private function message(\Throwable $exception): string
    {
        if (!$exception instanceof ValidationException) {
            return $exception->getMessage();
        }

        $messages = [];
        foreach ($exception->getConstraintViolationList() as $violation) {
            $path = $violation->getPropertyPath();
            $messages[] = ('' === $path ? '' : $path . ': ') . $violation->getMessage();
        }

        return implode("\n", $messages);
    }
}
