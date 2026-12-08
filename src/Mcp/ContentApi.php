<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Mcp;

use ApiPlatform\Metadata\Exception\HttpExceptionInterface as ApiPlatformHttpExceptionInterface;
use ApiPlatform\Validator\Exception\ValidationException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Silverback\ApiComponentsBundle\Helper\SubRequest\SubRequestKernel;
use Silverback\ApiComponentsBundle\Mercure\AnonymousResourceReader;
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
    public function patch(string $iri, array $body): ToolResponse
    {
        return $this->send(Request::METHOD_PATCH, $iri, [], 'application/merge-patch+json', $body);
    }

    /**
     * @param array<string, string|int> $query
     * @param array<string, mixed>      $body
     */
    private function send(string $method, string $iri, array $query, ?string $contentType = null, array $body = []): ToolResponse
    {
        $request = $this->createRequest($method, $iri . ([] === $query ? '' : '?' . http_build_query($query)), $contentType, $body);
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
            $this->forgetEntities();
        }
    }

    /**
     * @param array<string, mixed> $body
     */
    private function createRequest(string $method, string $uri, ?string $contentType, array $body): Request
    {
        $server = array_intersect_key($this->requestStack->getMainRequest()?->server->all() ?? [], array_flip(AnonymousResourceReader::DEPLOYMENT_SERVER_KEYS));
        $server['HTTP_ACCEPT'] = 'application/ld+json';
        if (null === $contentType) {
            return Request::create($uri, $method, [], [], [], $server);
        }
        $server['CONTENT_TYPE'] = $contentType;

        return Request::create($uri, $method, [], [], [], $server, json_encode((object) $body, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION));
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

    private function forgetEntities(): void
    {
        foreach ($this->registry->getManagers() as $name => $manager) {
            if ($manager instanceof EntityManagerInterface && !$manager->isOpen()) {
                $this->registry->resetManager($name);
                continue;
            }
            $manager->clear();
        }
    }
}
