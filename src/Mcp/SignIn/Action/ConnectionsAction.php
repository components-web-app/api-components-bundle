<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Mcp\SignIn\Action;

use Silverback\ApiComponentsBundle\AuditLog\AuditLog;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Mcp\SignIn\AllowedHosts;
use Silverback\ApiComponentsBundle\Mcp\SignIn\AssistantHost;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Connections;
use Silverback\ApiComponentsBundle\Mcp\SignIn\CsrfTokens;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Entity\AssistantAllowedHost;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Entity\AssistantConnection;
use Silverback\ApiComponentsBundle\Mcp\SignIn\LiveChangesGrant;
use Silverback\ApiComponentsBundle\Mcp\SignIn\SignInRouteLoader;
use Silverback\ApiComponentsBundle\Mcp\SignIn\SignInUrls;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final readonly class ConnectionsAction
{
    public function __construct(
        private SignedInAdmin $admin,
        private AllowedHosts $allowedHosts,
        private Connections $connections,
        private CsrfTokens $csrfTokens,
        private SignInUrls $urls,
        private UrlGeneratorInterface $urlGenerator,
        private LiveChangesGrant $liveChanges,
        private ?AuditLog $auditLog = null,
    ) {
    }

    public function read(): JsonResponse
    {
        $user = $this->admin->get();

        return new JsonResponse([
            '@id' => $this->urlGenerator->generate(SignInRouteLoader::CONNECTIONS),
            '@type' => 'AssistantConnections',
            'endpoint' => $this->urls->endpoint(),
            'csrfToken' => $this->csrfTokens->forSettings($user),
            'liveChangesOffered' => $this->liveChanges->isOffered(),
            'connections' => array_map($this->connection(...), $this->connections->of($user)),
            'allowedHosts' => [
                ...array_map(static fn (string $host): array => ['@id' => null, 'host' => $host, 'builtIn' => true], $this->allowedHosts->builtIn),
                ...array_map($this->allowedHost(...), $this->allowedHosts->of($user)),
            ],
        ]);
    }

    public function disconnect(string $id): Response
    {
        $user = $this->admin->get();
        $connection = $this->connections->find($user, $id);
        if (!$this->connections->disconnect($user, $id)) {
            throw new NotFoundHttpException();
        }
        $this->auditLog?->record(AuditLog::ASSISTANT_DISCONNECTED, $user, assistant: [$id, $connection?->clientName]);

        return new Response(status: 204);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $user = $this->admin->get();
        $body = $this->settingsBody($request, $user);
        if ($body instanceof JsonResponse) {
            return $body;
        }
        $connection = $this->connections->find($user, $id) ?? throw new NotFoundHttpException();
        if (!\is_bool($body['liveChanges'] ?? null)) {
            return LiveChangesGrant::violation('liveChanges', 'Send liveChanges as a boolean.');
        }
        $refusal = $this->liveChanges->refuse($user, $body);
        if (null !== $refusal) {
            return $refusal;
        }
        $this->connections->setLiveChanges($connection, $body['liveChanges']);

        return new JsonResponse($this->connection($connection));
    }

    public function addHost(Request $request): JsonResponse
    {
        $user = $this->admin->get();
        $body = $this->settingsBody($request, $user);
        if ($body instanceof JsonResponse) {
            return $body;
        }
        $host = \is_string($body['host'] ?? null) ? AssistantHost::normalise($body['host']) : null;
        if (null === $host) {
            return self::hostViolation('Enter a host such as assistant.example, with no https://, path, wildcard or IP address.');
        }
        $allowedHost = $this->allowedHosts->add($user, $host);

        return null === $allowedHost ? self::hostViolation('This host is already allowed.') : new JsonResponse($this->allowedHost($allowedHost), 201);
    }

    public function removeHost(string $id): Response
    {
        $user = $this->admin->get();
        $host = $this->allowedHosts->remove($user, $id) ?? throw new NotFoundHttpException();
        $this->connections->disconnectHost($user, $host);

        return new Response(status: 204);
    }

    /**
     * @return array<array-key, mixed>|JsonResponse
     */
    private function settingsBody(Request $request, AbstractUser $user): array|JsonResponse
    {
        $body = SignedInAdmin::json($request);
        $csrfToken = $body['csrfToken'] ?? null;
        if (!\is_string($csrfToken)) {
            throw new UnprocessableEntityHttpException('Send csrfToken as a string.');
        }
        if (!hash_equals($this->csrfTokens->forSettings($user), $csrfToken)) {
            return SignedInAdmin::forbidden(SignedInAdmin::CSRF, 'The csrfToken is not valid.');
        }

        return $body;
    }

    /**
     * @return array<string, mixed>
     */
    private function connection(AssistantConnection $connection): array
    {
        return [
            '@id' => $this->urlGenerator->generate(SignInRouteLoader::CONNECTION, ['id' => $connection->getId()]),
            'clientName' => $connection->clientName,
            'clientHost' => $connection->clientHost,
            'redirectHost' => $connection->redirectHost,
            'redirectUri' => $connection->redirectUri,
            'permissions' => $this->liveChanges->permissions($connection),
            'liveChanges' => $this->liveChanges->isOn($connection),
            'createdAt' => $connection->createdAt->format(\DATE_ATOM),
            'lastUsedAt' => $connection->lastUsedAt?->format(\DATE_ATOM),
        ];
    }

    /**
     * @return array{'@id': string, host: string, builtIn: false}
     */
    private function allowedHost(AssistantAllowedHost $allowedHost): array
    {
        return ['@id' => $this->urlGenerator->generate(SignInRouteLoader::ALLOWED_HOST, ['id' => $allowedHost->getId()]), 'host' => $allowedHost->host, 'builtIn' => false];
    }

    private static function hostViolation(string $message): JsonResponse
    {
        return new JsonResponse(['title' => 'An error occurred', 'status' => 422, 'detail' => 'host: ' . $message, 'violations' => [['propertyPath' => 'host', 'message' => $message]]], 422, ['Content-Type' => 'application/problem+json']);
    }
}
