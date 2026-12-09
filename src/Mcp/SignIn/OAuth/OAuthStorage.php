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

use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Entities\AuthCodeEntityInterface;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Entities\RefreshTokenEntityInterface;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Repositories\AccessTokenRepositoryInterface;
use League\OAuth2\Server\Repositories\AuthCodeRepositoryInterface;
use League\OAuth2\Server\Repositories\ClientRepositoryInterface;
use League\OAuth2\Server\Repositories\RefreshTokenRepositoryInterface;
use League\OAuth2\Server\Repositories\ScopeRepositoryInterface;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Connections;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Entity\CredentialType;
use Silverback\ApiComponentsBundle\Mcp\SignIn\SignInUrls;

final readonly class OAuthStorage implements AccessTokenRepositoryInterface, AuthCodeRepositoryInterface, ClientRepositoryInterface, RefreshTokenRepositoryInterface, ScopeRepositoryInterface
{
    public function __construct(private Connections $connections)
    {
    }

    public function getClientEntity(string $clientIdentifier): ?ClientEntityInterface
    {
        return '' === $clientIdentifier ? null : new Client($clientIdentifier);
    }

    public function validateClient(string $clientIdentifier, ?string $clientSecret, ?string $grantType): bool
    {
        return false;
    }

    public function getScopeEntityByIdentifier(string $identifier): ?ScopeEntityInterface
    {
        return \in_array($identifier, SignInUrls::PERMISSIONS, true) ? new Scope($identifier) : null;
    }

    public function finalizeScopes(array $scopes, string $grantType, ClientEntityInterface $clientEntity, ?string $userIdentifier = null, ?string $authCodeId = null): array
    {
        if (!$this->connections->canRefresh((string) $userIdentifier)) {
            $this->connections->end((string) $userIdentifier, Connections::REASON_REFRESH_REFUSED);

            throw OAuthServerException::invalidGrant();
        }

        return $scopes;
    }

    public function getNewAuthCode(): AuthCodeEntityInterface
    {
        return new AuthCode();
    }

    public function persistNewAuthCode(AuthCodeEntityInterface $authCodeEntity): void
    {
        $this->store(CredentialType::Code, $authCodeEntity->getIdentifier(), $authCodeEntity->getExpiryDateTime(), $authCodeEntity->getUserIdentifier());
    }

    public function isAuthCodeRevoked(string $codeId): bool
    {
        return !$this->connections->useOnce(CredentialType::Code, $codeId);
    }

    public function revokeAuthCode(string $codeId): void
    {
    }

    public function getNewToken(ClientEntityInterface $clientEntity, array $scopes, ?string $userIdentifier = null): AccessTokenEntityInterface
    {
        $accessToken = new AccessToken();
        $accessToken->setClient($clientEntity);
        $accessToken->setUserIdentifier((string) $userIdentifier);
        array_map($accessToken->addScope(...), $scopes);

        return $accessToken;
    }

    public function persistNewAccessToken(AccessTokenEntityInterface $accessTokenEntity): void
    {
        $this->store(CredentialType::Access, $accessTokenEntity->getIdentifier(), $accessTokenEntity->getExpiryDateTime(), $accessTokenEntity->getUserIdentifier());
    }

    public function revokeAccessToken(string $tokenId): void
    {
        $this->connections->deleteAccessToken($tokenId);
    }

    public function isAccessTokenRevoked(string $tokenId): bool
    {
        return null === $this->connections->findByAccessToken($tokenId);
    }

    public function getNewRefreshToken(): RefreshTokenEntityInterface
    {
        return new RefreshToken();
    }

    public function persistNewRefreshToken(RefreshTokenEntityInterface $refreshTokenEntity): void
    {
        $this->store(CredentialType::Refresh, $refreshTokenEntity->getIdentifier(), $refreshTokenEntity->getExpiryDateTime(), $refreshTokenEntity->getAccessToken()->getUserIdentifier());
    }

    public function isRefreshTokenRevoked(string $tokenId): bool
    {
        return !$this->connections->useOnce(CredentialType::Refresh, $tokenId);
    }

    public function revokeRefreshToken(string $tokenId): void
    {
    }

    private function store(CredentialType $type, #[\SensitiveParameter] string $identifier, \DateTimeImmutable $expiresAt, ?string $connectionId): void
    {
        if (!$this->connections->addCredential((string) $connectionId, $type, $identifier, $expiresAt)) {
            throw OAuthServerException::invalidGrant();
        }
    }
}
