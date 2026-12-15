<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Mercure;

use Silverback\ApiComponentsBundle\Helper\SubRequest\SubRequestKernel;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\Exception\AuthenticationException;

final class AnonymousResourceReader
{
    public const string REQUEST_ATTRIBUTE = '_cwa_anonymous_read';

    private const array DENIED_STATUSES = [Response::HTTP_UNAUTHORIZED, Response::HTTP_FORBIDDEN, Response::HTTP_NOT_FOUND];

    public const array DEPLOYMENT_SERVER_KEYS = [
        'HTTP_HOST',
        'SERVER_NAME',
        'SERVER_PORT',
        'HTTPS',
        'SCRIPT_FILENAME',
        'SCRIPT_NAME',
        'PHP_SELF',
        'ORIG_SCRIPT_NAME',
        'REMOTE_ADDR',
        'HTTP_FORWARDED',
        'HTTP_X_FORWARDED_HOST',
        'HTTP_X_FORWARDED_PROTO',
        'HTTP_X_FORWARDED_PORT',
        'HTTP_X_FORWARDED_PREFIX',
    ];

    /**
     * @param iterable<CallerScopedStateInterface> $callerScopedStates
     */
    public function __construct(
        private readonly SubRequestKernel $subRequestKernel,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly iterable $callerScopedStates,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public static function deploymentServer(?Request $request): array
    {
        return array_intersect_key($request?->server->all() ?? [], array_flip(self::DEPLOYMENT_SERVER_KEYS));
    }

    /**
     * @param array<string, mixed> $server
     */
    public function read(string $path, string $accept, array $server = []): ?string
    {
        $request = $this->createRequest($path, $accept, $server);
        $token = $this->tokenStorage->getToken();
        $restores = [];
        foreach ($this->callerScopedStates as $callerScopedState) {
            $restores[] = $callerScopedState->isolate();
        }
        $this->tokenStorage->setToken(null);

        try {
            $response = $this->subRequestKernel->handle($request);
        } catch (AccessDeniedException|AuthenticationException) {
            return null;
        } catch (HttpExceptionInterface $exception) {
            if (\in_array($exception->getStatusCode(), self::DENIED_STATUSES, true)) {
                return null;
            }

            throw $exception;
        } finally {
            $this->tokenStorage->setToken($token);
            foreach (array_reverse($restores) as $restore) {
                $restore();
            }
        }

        if (Response::HTTP_OK !== $response->getStatusCode()) {
            return null;
        }

        return (string) $response->getContent();
    }

    /**
     * @param array<string, mixed> $server
     */
    private function createRequest(string $path, string $accept, array $server): Request
    {
        $server = array_intersect_key($server, array_flip(self::DEPLOYMENT_SERVER_KEYS));
        $server['HTTP_ACCEPT'] = $accept;

        $request = Request::create($path, Request::METHOD_GET, [], [], [], $server);
        $request->headers->remove('Accept-Language');
        $request->attributes->set(self::REQUEST_ATTRIBUTE, true);

        return $request;
    }
}
