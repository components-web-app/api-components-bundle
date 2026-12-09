<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Mcp\SignIn;

use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class ClientMetadataFetcher
{
    public const int MAX_BYTES = 20_000;
    public const int MAX_ID_LENGTH = 255;
    private const int MAX_NAME_LENGTH = 100;

    public function __construct(private HttpClientInterface $client)
    {
    }

    public function fetch(string $clientId, RedirectUri $redirectUri): ClientMetadata
    {
        $url = RedirectUri::fromString($clientId);
        if (
            null === $url
            || \strlen($clientId) > self::MAX_ID_LENGTH
            || $url->host !== $url->name
            || AssistantHost::isLoopback($url->host)
            || 1 !== preg_match('~\A/[^?]+\z~', $url->target)
            || 1 === preg_match('~/(?:\.|%2e){1,2}(?:/|\z)~i', $url->target)
        ) {
            throw new InvalidSignInRequestException('The client_id must be the https address of a client metadata document.');
        }

        $metadata = json_decode($this->download($clientId), true, 16);
        if (!\is_array($metadata) || ($metadata['client_id'] ?? null) !== $clientId || !\is_array($metadata['redirect_uris'] ?? null)) {
            throw new InvalidSignInRequestException('The client metadata document is not valid for this client_id.');
        }
        if (!array_any($metadata['redirect_uris'], static fn (mixed $registered): bool => \is_string($registered) && $redirectUri->matches($registered))) {
            throw new InvalidSignInRequestException('The redirect_uri is not in the client metadata document.');
        }
        $supported = $metadata['token_endpoint_auth_methods_supported'] ?? [];
        if ('none' !== ($metadata['token_endpoint_auth_method'] ?? 'none') && !(\is_array($supported) && \in_array('none', $supported, true))) {
            throw new InvalidSignInRequestException('Only clients that can connect without a secret are supported.');
        }

        return new ClientMetadata($clientId, self::readableName($metadata['client_name'] ?? null) ?? $url->host, $url->host);
    }

    private static function readableName(mixed $name): ?string
    {
        if (!\is_string($name)) {
            return null;
        }
        $name = trim((string) preg_replace('/[\p{C}\p{Z}\s]+/u', ' ', $name));

        return '' === $name ? null : mb_substr($name, 0, self::MAX_NAME_LENGTH);
    }

    private function download(string $url): string
    {
        $body = '';
        try {
            $response = $this->client->request('GET', $url, [
                'headers' => ['Accept' => 'application/json'],
                'max_redirects' => 0,
                'timeout' => 3,
                'max_duration' => 5,
                'no_proxy' => '*',
                'buffer' => false,
            ]);
            if (200 !== $response->getStatusCode()) {
                throw new InvalidSignInRequestException('The client metadata document could not be read.');
            }
            foreach ($this->client->stream($response) as $chunk) {
                $body .= $chunk->getContent();
                if (\strlen($body) > self::MAX_BYTES) {
                    $response->cancel();
                    throw new InvalidSignInRequestException('The client metadata document is too large.');
                }
            }
        } catch (ExceptionInterface) {
            throw new InvalidSignInRequestException('The client metadata document could not be read.');
        }

        return $body;
    }
}
