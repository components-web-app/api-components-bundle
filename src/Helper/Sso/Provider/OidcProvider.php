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
use Silverback\ApiComponentsBundle\Helper\Sso\Oidc\OidcDiscovery;
use Silverback\ApiComponentsBundle\Helper\Sso\SsoProviders;

final readonly class OidcProvider implements SsoProviderInterface
{
    public const string NAME_PATTERN = '/\A[a-z][a-z0-9_-]{0,31}\z/';
    public const array DEFAULT_SCOPES = ['openid', 'email', 'profile'];
    public const array DEFAULT_CLAIMS = ['subject' => 'sub', 'email' => 'email', 'email_verified' => 'email_verified'];

    /**
     * @param list<string>                                                  $scopes
     * @param array{subject: string, email: string, email_verified: string} $claims
     * @param list<string>                                                  $allowedDomains
     */
    public function __construct(
        private string $name,
        private string $label,
        private OidcDiscovery $discovery,
        private OAuthHttp $http,
        private IdTokenValidator $idTokens,
        private string $issuer,
        private string $clientId,
        #[\SensitiveParameter]
        private string $clientSecret,
        private array $scopes = self::DEFAULT_SCOPES,
        private array $claims = self::DEFAULT_CLAIMS,
        private array $allowedDomains = [],
        private bool $isAutoLinkEnabled = true,
        private bool $isEmailTrustedWithoutVerifiedClaim = false,
    ) {
    }

    public static function isName(mixed $name): bool
    {
        return \is_string($name) && 1 === preg_match(self::NAME_PATTERN, $name) && !\array_key_exists($name, SsoProviders::PRESETS);
    }

    public function id(): string
    {
        return $this->name;
    }

    public function label(): string
    {
        return $this->label;
    }

    public function authorizationUrl(string $redirectUri, string $state, string $codeChallenge, string $nonce, bool $isReauthentication = false): string
    {
        $endpoint = $this->discovery->configuration($this->issuer)->authorizationEndpoint;

        return $endpoint . (str_contains($endpoint, '?') ? '&' : '?') . http_build_query([
            'response_type' => 'code',
            'client_id' => $this->clientId,
            'redirect_uri' => $redirectUri,
            'scope' => implode(' ', $this->scopes),
            'state' => $state,
            'code_challenge' => $codeChallenge,
            'code_challenge_method' => 'S256',
            'nonce' => $nonce,
        ] + ($isReauthentication ? ['prompt' => 'login', 'max_age' => '0'] : []), '', '&', \PHP_QUERY_RFC3986);
    }

    public function reportsAuthenticationTime(): bool
    {
        return true;
    }

    public function identify(string $code, #[\SensitiveParameter] string $codeVerifier, string $nonce, string $redirectUri): ProviderIdentity
    {
        $configuration = $this->discovery->configuration($this->issuer);
        $tokens = $this->http->post($configuration->tokenEndpoint, [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'client_id' => $this->clientId,
            'client_secret' => $this->clientSecret,
            'redirect_uri' => $redirectUri,
            'code_verifier' => $codeVerifier,
        ]);
        if (!\is_string($tokens['id_token'] ?? null)) {
            throw new ProviderException(\sprintf('%s returned no ID token.', $this->label));
        }
        $claims = $this->idTokens->validate($tokens['id_token'], $configuration->jwksUri, $this->clientId, $nonce, static fn (array $claims): bool => $claims['iss'] === $configuration->issuer);
        $subject = $claims[$this->claims['subject']] ?? null;
        if (\is_int($subject)) {
            $subject = (string) $subject;
        }
        if (!\is_string($subject) || '' === $subject) {
            throw new ProviderException(\sprintf('The %s ID token has no %s claim.', $this->label, $this->claims['subject']));
        }
        $email = self::string($claims, $this->claims['email']);
        $verifiedClaim = $claims[$this->claims['email_verified']] ?? null;
        $isVerified = true === $verifiedClaim || (null === $verifiedClaim && $this->isEmailTrustedWithoutVerifiedClaim);
        $verifiedEmail = $isVerified ? $email : null;

        return new ProviderIdentity(
            $subject,
            $email,
            $verifiedEmail,
            $this->isAutoLinkEnabled && EmailDomain::isIn($verifiedEmail, $this->allowedDomains),
            \is_int($claims['auth_time'] ?? null) ? $claims['auth_time'] : null,
        );
    }

    /**
     * @param array<string, mixed> $claims
     */
    private static function string(array $claims, string $claim): ?string
    {
        $value = $claims[$claim] ?? null;

        return \is_string($value) && '' !== $value ? $value : null;
    }
}
