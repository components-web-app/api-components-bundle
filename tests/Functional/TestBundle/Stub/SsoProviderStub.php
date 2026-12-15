<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Stub;

use Silverback\ApiComponentsBundle\Helper\Sso\Pkce;
use Silverback\ApiComponentsBundle\Helper\Sso\Provider\GitHubProvider;
use Silverback\ApiComponentsBundle\Helper\Sso\Provider\GoogleProvider;
use Silverback\ApiComponentsBundle\Helper\Sso\Provider\MicrosoftProvider;
use Symfony\Component\HttpClient\Response\MockResponse;

final class SsoProviderStub
{
    public const string KID = 'stub-key';
    public const string GOOGLE_ACCESS_TOKEN = 'ya29.stub-google-access-token';
    public const string MICROSOFT_ACCESS_TOKEN = 'eyJ0.stub-microsoft-access-token';
    public const string GITHUB_ACCESS_TOKEN = 'gho_stubGitHubAccessToken';
    public const string REFRESH_TOKEN = 'stub-provider-refresh-token';
    public const string OIDC_PROVIDER = 'acme';
    public const string OIDC_ISSUER = 'https://idp.example.org/realms/acme';
    public const string OIDC_AUTHORIZATION_ENDPOINT = self::OIDC_ISSUER . '/protocol/openid-connect/auth';
    public const string OIDC_TOKEN_ENDPOINT = self::OIDC_ISSUER . '/protocol/openid-connect/token';
    public const string OIDC_JWKS_URI = self::OIDC_ISSUER . '/protocol/openid-connect/certs';
    public const string OIDC_ACCESS_TOKEN = 'stub-oidc-access-token';

    /** @var array<string, string>|null */
    private static ?array $keyPair = null;

    /** @var array<string, array<string, mixed>> */
    private static array $claims = [];

    /** @var array<string, string|null> */
    private static array $rawIdTokens = [];

    private static ?string $expectedChallenge = null;

    private static ?string $tokenError = null;

    private static bool $isDiscoveryDown = false;

    /** @var array<string, mixed> */
    private static array $discoveryOverrides = [];

    /** @var array<string, mixed>|null */
    private static ?array $gitHubUser = null;

    /** @var list<array<string, mixed>>|null */
    private static ?array $gitHubEmails = null;

    /** @var list<array{method: string, url: string, body: array<string, string>}> */
    private static array $requests = [];

    public static function reset(): void
    {
        self::$claims = [];
        self::$rawIdTokens = [];
        self::$expectedChallenge = null;
        self::$tokenError = null;
        self::$isDiscoveryDown = false;
        self::$discoveryOverrides = [];
        self::$gitHubUser = null;
        self::$gitHubEmails = null;
        self::$requests = [];
    }

    /**
     * @param array<string, mixed> $claims
     */
    public static function willIssue(string $provider, array $claims): void
    {
        self::$claims[$provider] = $claims;
    }

    public static function willReturnIdToken(string $provider, ?string $idToken): void
    {
        self::$rawIdTokens[$provider] = $idToken;
    }

    public static function expectChallenge(?string $challenge): void
    {
        self::$expectedChallenge = $challenge;
    }

    public static function failTokenRequestWith(string $error): void
    {
        self::$tokenError = $error;
    }

    public static function takeDiscoveryDown(): void
    {
        self::$isDiscoveryDown = true;
    }

    /**
     * @param array<string, mixed> $overrides
     */
    public static function discoveryDocumentWith(array $overrides): void
    {
        self::$discoveryOverrides = $overrides;
    }

    /**
     * @return array<string, mixed>
     */
    public static function discoveryDocument(): array
    {
        return self::$discoveryOverrides + [
            'issuer' => self::OIDC_ISSUER,
            'authorization_endpoint' => self::OIDC_AUTHORIZATION_ENDPOINT,
            'token_endpoint' => self::OIDC_TOKEN_ENDPOINT,
            'jwks_uri' => self::OIDC_JWKS_URI,
        ];
    }

    /**
     * @param array<string, mixed>       $user
     * @param list<array<string, mixed>> $emails
     */
    public static function gitHubAccount(array $user, array $emails): void
    {
        self::$gitHubUser = $user;
        self::$gitHubEmails = $emails;
    }

    /**
     * @return list<array{method: string, url: string, body: array<string, string>}>
     */
    public static function requests(): array
    {
        return self::$requests;
    }

    /**
     * @param array<string, mixed> $claims
     * @param array<string, mixed> $header
     */
    public static function idToken(array $claims, array $header = ['alg' => 'RS256', 'kid' => self::KID], ?string $privateKey = null): string
    {
        $signingInput = self::base64Url((string) json_encode($header)) . '.' . self::base64Url((string) json_encode($claims));
        openssl_sign($signingInput, $signature, $privateKey ?? self::keyPair()['private'], \OPENSSL_ALGO_SHA256);

        return $signingInput . '.' . self::base64Url($signature);
    }

    public static function otherPrivateKey(): string
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => \OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $pem);

        return $pem;
    }

    /**
     * @return array{keys: list<array<string, string>>}
     */
    public static function jwks(): array
    {
        $pair = self::keyPair();

        return ['keys' => [
            ['kty' => 'EC', 'kid' => 'ignored-ec-key', 'crv' => 'P-256', 'x' => 'AA', 'y' => 'AA'],
            ['kty' => 'RSA', 'use' => 'sig', 'alg' => 'RS256', 'kid' => self::KID, 'n' => $pair['n'], 'e' => $pair['e']],
        ]];
    }

    /**
     * @param array<string, mixed> $options
     */
    public function __invoke(string $method, string $url, array $options = []): MockResponse
    {
        parse_str(\is_string($options['body'] ?? null) ? $options['body'] : '', $body);
        self::$requests[] = ['method' => $method, 'url' => $url, 'body' => array_map(strval(...), $body)];
        $authorization = implode(',', array_filter($options['headers'] ?? [], static fn (string $header): bool => str_starts_with(strtolower($header), 'authorization:')));

        return match (true) {
            self::OIDC_ISSUER . '/.well-known/openid-configuration' === $url => self::$isDiscoveryDown ? new MockResponse('', ['http_code' => 503]) : self::json(self::discoveryDocument()),
            self::OIDC_TOKEN_ENDPOINT === $url => $this->token($body, self::OIDC_PROVIDER, self::OIDC_ACCESS_TOKEN),
            self::OIDC_JWKS_URI === $url, GoogleProvider::JWKS_URL === $url, str_starts_with($url, MicrosoftProvider::BASE_URL) && str_ends_with($url, '/discovery/v2.0/keys') => self::json(self::jwks()),
            GoogleProvider::TOKEN_URL === $url => $this->token($body, 'google', self::GOOGLE_ACCESS_TOKEN),
            str_starts_with($url, MicrosoftProvider::BASE_URL) && str_ends_with($url, '/oauth2/v2.0/token') => $this->token($body, 'microsoft', self::MICROSOFT_ACCESS_TOKEN),
            GitHubProvider::TOKEN_URL === $url => $this->token($body, 'github', self::GITHUB_ACCESS_TOKEN),
            GitHubProvider::USER_URL === $url => self::gitHub($authorization, self::$gitHubUser),
            GitHubProvider::EMAILS_URL === $url => self::gitHub($authorization, self::$gitHubEmails),
            default => new MockResponse('', ['http_code' => 404]),
        };
    }

    /**
     * @param array<array-key, mixed> $body
     */
    private function token(array $body, string $provider, string $accessToken): MockResponse
    {
        if (null !== self::$tokenError) {
            return self::json(['error' => self::$tokenError], 'github' === $provider ? 200 : 400);
        }
        if (null !== self::$expectedChallenge && Pkce::challenge((string) ($body['code_verifier'] ?? '')) !== self::$expectedChallenge) {
            return self::json(['error' => 'invalid_grant', 'error_description' => 'PKCE verification failed.'], 400);
        }
        if ('github' === $provider) {
            return self::json(['access_token' => $accessToken, 'token_type' => 'bearer', 'scope' => 'read:user,user:email']);
        }

        return self::json(array_filter([
            'access_token' => $accessToken,
            'refresh_token' => self::REFRESH_TOKEN,
            'token_type' => 'Bearer',
            'expires_in' => 3599,
            'id_token' => \array_key_exists($provider, self::$rawIdTokens) ? self::$rawIdTokens[$provider] : self::idToken(self::$claims[$provider] ?? []),
        ], static fn (mixed $value): bool => null !== $value));
    }

    private static function gitHub(string $authorization, mixed $body): MockResponse
    {
        if (!str_contains($authorization, 'Bearer ' . self::GITHUB_ACCESS_TOKEN) || null === $body) {
            return self::json(['message' => 'Bad credentials'], 401);
        }

        return self::json($body);
    }

    private static function json(mixed $body, int $status = 200): MockResponse
    {
        return new MockResponse((string) json_encode($body), ['http_code' => $status, 'response_headers' => ['content-type' => 'application/json']]);
    }

    /**
     * @return array{private: string, n: string, e: string}
     */
    private static function keyPair(): array
    {
        if (null === self::$keyPair) {
            $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => \OPENSSL_KEYTYPE_RSA]);
            openssl_pkey_export($key, $pem);
            $details = openssl_pkey_get_details($key);
            self::$keyPair = ['private' => $pem, 'n' => self::base64Url($details['rsa']['n']), 'e' => self::base64Url($details['rsa']['e'])];
        }

        return self::$keyPair;
    }

    private static function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
