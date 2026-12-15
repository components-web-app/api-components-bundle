<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Helper\Sso\Oidc;

final readonly class OidcConfiguration
{
    public function __construct(
        public string $issuer,
        public string $authorizationEndpoint,
        public string $tokenEndpoint,
        public string $jwksUri,
    ) {
    }

    /**
     * @param array<array-key, mixed> $document
     */
    public static function fromDocument(array $document, string $issuer): ?self
    {
        if (!self::isHttpsUrl($document['issuer'] ?? null) || $document['issuer'] !== $issuer) {
            return null;
        }
        $endpoints = [];
        foreach (['authorization_endpoint', 'token_endpoint', 'jwks_uri'] as $key) {
            $endpoint = $document[$key] ?? null;
            if (!self::isHttpsUrl($endpoint)) {
                return null;
            }
            $endpoints[] = $endpoint;
        }

        return new self($issuer, ...$endpoints);
    }

    /**
     * @phpstan-assert-if-true string $url
     */
    public static function isHttpsUrl(mixed $url): bool
    {
        if (!\is_string($url) || 1 === preg_match('/\s/', $url)) {
            return false;
        }
        $parts = parse_url($url);

        return \is_array($parts) && 'https' === ($parts['scheme'] ?? null) && '' !== ($parts['host'] ?? '');
    }

    /**
     * @return array{issuer: string, authorization_endpoint: string, token_endpoint: string, jwks_uri: string}
     */
    public function toDocument(): array
    {
        return ['issuer' => $this->issuer, 'authorization_endpoint' => $this->authorizationEndpoint, 'token_endpoint' => $this->tokenEndpoint, 'jwks_uri' => $this->jwksUri];
    }
}
