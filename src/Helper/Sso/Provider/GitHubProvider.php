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
use Silverback\ApiComponentsBundle\Helper\Sso\SsoProviders;

final readonly class GitHubProvider implements SsoProviderInterface
{
    public const string AUTHORIZE_URL = 'https://github.com/login/oauth/authorize';
    public const string TOKEN_URL = 'https://github.com/login/oauth/access_token';
    public const string USER_URL = 'https://api.github.com/user';
    public const string EMAILS_URL = 'https://api.github.com/user/emails';
    public const array API_HEADERS = ['X-GitHub-Api-Version' => '2022-11-28', 'User-Agent' => 'CWA-API-Components'];

    public function __construct(
        private OAuthHttp $http,
        private string $clientId,
        #[\SensitiveParameter]
        private string $clientSecret,
    ) {
    }

    public function id(): string
    {
        return SsoProviders::GITHUB;
    }

    public function label(): string
    {
        return SsoProviders::PRESETS[SsoProviders::GITHUB];
    }

    public function authorizationUrl(string $redirectUri, string $state, string $codeChallenge, string $nonce, bool $isReauthentication = false): string
    {
        return self::AUTHORIZE_URL . '?' . http_build_query([
            'client_id' => $this->clientId,
            'redirect_uri' => $redirectUri,
            'scope' => 'read:user user:email',
            'state' => $state,
            'code_challenge' => $codeChallenge,
            'code_challenge_method' => 'S256',
            'allow_signup' => 'false',
        ] + ($isReauthentication ? ['prompt' => 'select_account'] : []), '', '&', \PHP_QUERY_RFC3986);
    }

    public function reportsAuthenticationTime(): bool
    {
        return false;
    }

    public function identify(string $code, #[\SensitiveParameter] string $codeVerifier, string $nonce, string $redirectUri): ProviderIdentity
    {
        $tokens = $this->http->post(self::TOKEN_URL, [
            'client_id' => $this->clientId,
            'client_secret' => $this->clientSecret,
            'code' => $code,
            'redirect_uri' => $redirectUri,
            'code_verifier' => $codeVerifier,
        ]);
        $accessToken = $tokens['access_token'] ?? null;
        if (!\is_string($accessToken) || '' === $accessToken) {
            throw new ProviderException('GitHub returned no access token.');
        }
        $user = $this->http->get(self::USER_URL, $accessToken, self::API_HEADERS);
        if (!\is_int($user['id'] ?? null) || $user['id'] < 1) {
            throw new ProviderException('GitHub returned no user id.');
        }
        $email = self::primaryVerifiedEmail($this->http->get(self::EMAILS_URL, $accessToken, self::API_HEADERS));

        return new ProviderIdentity((string) $user['id'], $email, null, false);
    }

    /**
     * @param array<array-key, mixed> $emails
     */
    public static function primaryVerifiedEmail(array $emails): ?string
    {
        foreach ($emails as $email) {
            if (\is_array($email) && true === ($email['primary'] ?? null) && true === ($email['verified'] ?? null) && \is_string($email['email'] ?? null)) {
                return $email['email'];
            }
        }

        return null;
    }
}
