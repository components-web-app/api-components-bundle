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

final readonly class GoogleProvider implements SsoProviderInterface
{
    public const string AUTHORIZE_URL = 'https://accounts.google.com/o/oauth2/v2/auth';
    public const string TOKEN_URL = 'https://oauth2.googleapis.com/token';
    public const string JWKS_URL = 'https://www.googleapis.com/oauth2/v3/certs';
    public const array ISSUERS = ['https://accounts.google.com', 'accounts.google.com'];

    /**
     * @param list<string> $allowedDomains
     */
    public function __construct(
        private OAuthHttp $http,
        private IdTokenValidator $idTokens,
        private string $clientId,
        #[\SensitiveParameter]
        private string $clientSecret,
        private array $allowedDomains,
    ) {
    }

    public function id(): string
    {
        return SsoProviders::GOOGLE;
    }

    public function label(): string
    {
        return SsoProviders::PRESETS[SsoProviders::GOOGLE];
    }

    public function authorizationUrl(string $redirectUri, string $state, string $codeChallenge, string $nonce, bool $isReauthentication = false): string
    {
        return self::AUTHORIZE_URL . '?' . http_build_query([
            'response_type' => 'code',
            'client_id' => $this->clientId,
            'redirect_uri' => $redirectUri,
            'scope' => 'openid email',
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
        $tokens = $this->http->post(self::TOKEN_URL, [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'client_id' => $this->clientId,
            'client_secret' => $this->clientSecret,
            'redirect_uri' => $redirectUri,
            'code_verifier' => $codeVerifier,
        ]);
        if (!\is_string($tokens['id_token'] ?? null)) {
            throw new ProviderException('Google returned no ID token.');
        }
        $claims = $this->idTokens->validate($tokens['id_token'], self::JWKS_URL, $this->clientId, $nonce, static fn (array $claims): bool => \in_array($claims['iss'], self::ISSUERS, true));
        $email = \is_string($claims['email'] ?? null) ? $claims['email'] : null;
        $verifiedEmail = true === ($claims['email_verified'] ?? null) ? $email : null;
        $hostedDomain = \is_string($claims['hd'] ?? null) ? mb_strtolower($claims['hd']) : null;

        return new ProviderIdentity(
            (string) $claims['sub'],
            $email,
            $verifiedEmail,
            null !== $hostedDomain && EmailDomain::of($verifiedEmail) === $hostedDomain && EmailDomain::isIn($verifiedEmail, $this->allowedDomains),
            \is_int($claims['auth_time'] ?? null) ? $claims['auth_time'] : null,
        );
    }
}
