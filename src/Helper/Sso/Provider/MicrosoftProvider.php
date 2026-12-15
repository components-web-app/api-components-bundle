<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Helper\Sso\Provider;

use Silverback\ApiComponentsBundle\Exception\ProviderException;
use Silverback\ApiComponentsBundle\Helper\Sso\EmailDomain;
use Silverback\ApiComponentsBundle\Helper\Sso\IdToken\IdTokenValidator;
use Silverback\ApiComponentsBundle\Helper\Sso\SsoProviders;

final readonly class MicrosoftProvider implements SsoProviderInterface
{
    public const string BASE_URL = 'https://login.microsoftonline.com/';
    public const string CONSUMERS_TENANT_ID = '9188040d-6c67-4c5b-b112-36a304b66dad';
    public const array TENANT_KEYWORDS = ['common', 'organizations', 'consumers'];
    private const string TENANT_ID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';

    /**
     * @param list<string> $allowedTenants
     * @param list<string> $allowedDomains
     */
    public function __construct(
        private OAuthHttp $http,
        private IdTokenValidator $idTokens,
        private string $clientId,
        #[\SensitiveParameter]
        private string $clientSecret,
        private string $tenant,
        private array $allowedTenants,
        private array $allowedDomains,
    ) {
    }

    public static function isTenant(mixed $tenant): bool
    {
        return \is_string($tenant) && (\in_array($tenant, self::TENANT_KEYWORDS, true) || 1 === preg_match(self::TENANT_ID_PATTERN, $tenant));
    }

    public function id(): string
    {
        return SsoProviders::MICROSOFT;
    }

    public function label(): string
    {
        return SsoProviders::PRESETS[SsoProviders::MICROSOFT];
    }

    public function authorizationUrl(string $redirectUri, string $state, string $codeChallenge, string $nonce, bool $isReauthentication = false): string
    {
        return $this->endpoint('oauth2/v2.0/authorize') . '?' . http_build_query([
            'response_type' => 'code',
            'response_mode' => 'query',
            'client_id' => $this->clientId,
            'redirect_uri' => $redirectUri,
            'scope' => 'openid email profile',
            'state' => $state,
            'code_challenge' => $codeChallenge,
            'code_challenge_method' => 'S256',
            'nonce' => $nonce,
        ] + ($isReauthentication ? ['prompt' => 'login', 'max_age' => '0'] : ['prompt' => 'select_account']), '', '&', \PHP_QUERY_RFC3986);
    }

    public function reportsAuthenticationTime(): bool
    {
        return true;
    }

    public function identify(string $code, #[\SensitiveParameter] string $codeVerifier, string $nonce, string $redirectUri): ProviderIdentity
    {
        $tokens = $this->http->post($this->endpoint('oauth2/v2.0/token'), [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'client_id' => $this->clientId,
            'client_secret' => $this->clientSecret,
            'redirect_uri' => $redirectUri,
            'code_verifier' => $codeVerifier,
            'scope' => 'openid email profile',
        ]);
        if (!\is_string($tokens['id_token'] ?? null)) {
            throw new ProviderException('Microsoft returned no ID token.');
        }
        $claims = $this->idTokens->validate($tokens['id_token'], $this->endpoint('discovery/v2.0/keys'), $this->clientId, $nonce, $this->isIssuer(...));
        if (!\is_string($claims['oid'] ?? null) || '' === $claims['oid']) {
            throw new ProviderException('The Microsoft ID token has no object id.');
        }
        $tenantId = (string) $claims['tid'];
        $claimedEmail = \is_string($claims['email'] ?? null) ? $claims['email'] : null;
        $email = $claimedEmail ?? (\is_string($claims['preferred_username'] ?? null) && str_contains($claims['preferred_username'], '@') ? $claims['preferred_username'] : null);
        $verifiedEmail = true === ($claims['xms_edov'] ?? null) && \in_array($tenantId, $this->allowedTenants, true) ? $claimedEmail : null;

        return new ProviderIdentity($tenantId . ':' . mb_strtolower($claims['oid']), $email, $verifiedEmail, EmailDomain::isIn($verifiedEmail, $this->allowedDomains), \is_int($claims['auth_time'] ?? null) ? $claims['auth_time'] : null);
    }

    /**
     * @param array<string, mixed> $claims
     */
    public function isIssuer(array $claims): bool
    {
        $tenantId = $claims['tid'] ?? null;
        if (!\is_string($tenantId) || 1 !== preg_match(self::TENANT_ID_PATTERN, $tenantId) || ($claims['iss'] ?? null) !== self::BASE_URL . $tenantId . '/v2.0') {
            return false;
        }
        if ([] !== $this->allowedTenants && !\in_array($tenantId, $this->allowedTenants, true)) {
            return false;
        }

        return match ($this->tenant) {
            'common' => true,
            'organizations' => self::CONSUMERS_TENANT_ID !== $tenantId,
            'consumers' => self::CONSUMERS_TENANT_ID === $tenantId,
            default => $this->tenant === $tenantId,
        };
    }

    private function endpoint(string $path): string
    {
        return self::BASE_URL . $this->tenant . '/' . $path;
    }
}
