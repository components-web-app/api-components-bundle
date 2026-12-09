<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Mcp\SignIn\OAuth;

use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Grant\AuthCodeGrant;
use League\OAuth2\Server\Grant\RefreshTokenGrant;
use League\OAuth2\Server\RequestTypes\AuthorizationRequest;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Entity\AssistantAuthorizationRequest;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Entity\AssistantConnection;
use Silverback\ApiComponentsBundle\Mcp\SignIn\SignInUrls;
use Silverback\ApiComponentsBundle\Security\DerivedKey;

final class AssistantOAuthServer
{
    public const string CODE_LIFETIME = 'PT60S';
    public const string ACCESS_TOKEN_LIFETIME = 'PT15M';
    public const string REFRESH_TOKEN_LIFETIME = 'P30D';

    private const string CODE_GRANT = 'authorization_code';
    private const array TOKEN_PARAMETERS = ['grant_type', 'client_id', 'code', 'redirect_uri', 'code_verifier', 'refresh_token'];

    private ?AuthorizationServer $server = null;

    public function __construct(
        private readonly OAuthStorage $storage,
        private readonly SignInUrls $urls,
        private readonly ServerRequestFactoryInterface $requestFactory,
        private readonly ResponseFactoryInterface $responseFactory,
        #[\SensitiveParameter]
        private readonly string $secret,
    ) {
    }

    public function approve(AssistantAuthorizationRequest $request, AssistantConnection $connection): string
    {
        return $this->complete($request, (string) $connection->getId(), true);
    }

    public function deny(AssistantAuthorizationRequest $request): string
    {
        return $this->complete($request, 'denied', false);
    }

    /**
     * @param array<string, string> $parameters
     */
    public function issueTokens(#[\SensitiveParameter] array $parameters): ResponseInterface
    {
        $response = $this->responseFactory->createResponse();
        if (!\in_array($parameters['resource'] ?? null, [null, $this->urls->endpoint()], true)) {
            return (new OAuthServerException('The resource is not this MCP endpoint.', 0, 'invalid_target', 400))->generateHttpResponse($response);
        }
        $request = $this->requestFactory->createServerRequest('POST', $this->urls->token())
            ->withParsedBody(array_intersect_key($parameters, array_flip(self::TOKEN_PARAMETERS)));
        try {
            return $this->server()->respondToAccessTokenRequest($request, $response);
        } catch (OAuthServerException $exception) {
            return $exception->generateHttpResponse($response);
        }
    }

    /**
     * @param non-empty-string $connectionId
     */
    private function complete(AssistantAuthorizationRequest $request, string $connectionId, bool $isApproved): string
    {
        $authorizationRequest = new AuthorizationRequest();
        $authorizationRequest->setGrantTypeId(self::CODE_GRANT);
        $authorizationRequest->setClient(new Client($request->clientId));
        $authorizationRequest->setRedirectUri($request->redirectUri);
        $authorizationRequest->setCodeChallenge($request->codeChallenge);
        $authorizationRequest->setCodeChallengeMethod('S256');
        $authorizationRequest->setScopes(array_map(static fn (string $permission): Scope => new Scope($permission), SignInUrls::PERMISSIONS));
        $authorizationRequest->setUser(new ConnectionOwner($connectionId));
        $authorizationRequest->setAuthorizationApproved($isApproved);
        if (null !== $request->state) {
            $authorizationRequest->setState($request->state);
        }

        $response = $this->responseFactory->createResponse();
        try {
            $response = $this->server()->completeAuthorizationRequest($authorizationRequest, $response);
        } catch (OAuthServerException $exception) {
            if (!$exception->hasRedirect()) {
                throw $exception;
            }
            $response = $exception->generateHttpResponse($response);
        }

        return $response->getHeaderLine('Location') . '&' . http_build_query(['iss' => $this->urls->issuer()]);
    }

    private function server(): AuthorizationServer
    {
        if (null !== $this->server) {
            return $this->server;
        }

        $server = new AuthorizationServer($this->storage, $this->storage, $this->storage, new UnusedSigningKey(), $this->encryptionKey('cwa-assistant-encryption'), new TokenResponse());
        $accessTokenLifetime = new \DateInterval(self::ACCESS_TOKEN_LIFETIME);
        $refreshTokenLifetime = new \DateInterval(self::REFRESH_TOKEN_LIFETIME);
        $codeGrant = new AuthCodeGrant($this->storage, $this->storage, new \DateInterval(self::CODE_LIFETIME));
        $codeGrant->setRefreshTokenTTL($refreshTokenLifetime);
        $server->enableGrantType($codeGrant, $accessTokenLifetime);
        $codeGrant->setEncryptionKey($this->encryptionKey('cwa-assistant-code'));
        $refreshGrant = new RefreshTokenGrant($this->storage);
        $refreshGrant->setRefreshTokenTTL($refreshTokenLifetime);
        $server->enableGrantType($refreshGrant, $accessTokenLifetime);

        return $this->server = $server;
    }

    private function encryptionKey(string $purpose): string
    {
        return bin2hex(DerivedKey::from($this->secret, $purpose));
    }
}
