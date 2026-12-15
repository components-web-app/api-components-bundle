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
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class OAuthHttp
{
    public const int TIMEOUT = 10;

    public function __construct(private HttpClientInterface $client)
    {
    }

    /**
     * @param array<string, string> $fields
     *
     * @return array<array-key, mixed>
     */
    public function post(string $url, #[\SensitiveParameter] array $fields): array
    {
        return $this->request('POST', $url, ['body' => $fields, 'headers' => ['Accept' => 'application/json']]);
    }

    /**
     * @param array<string, string> $headers
     *
     * @return array<array-key, mixed>
     */
    public function get(string $url, #[\SensitiveParameter] string $accessToken, array $headers = []): array
    {
        return $this->request('GET', $url, ['headers' => ['Accept' => 'application/json', 'Authorization' => 'Bearer ' . $accessToken] + $headers]);
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<array-key, mixed>
     */
    private function request(string $method, string $url, array $options): array
    {
        try {
            $response = $this->client->request($method, $url, $options + ['timeout' => self::TIMEOUT, 'max_duration' => self::TIMEOUT]);
            $status = $response->getStatusCode();
            $body = $response->toArray(false);
        } catch (ExceptionInterface $exception) {
            throw new ProviderException(\sprintf('The request to %s failed.', $url), 0, $exception);
        }
        if (200 !== $status || isset($body['error'])) {
            throw new ProviderException(\sprintf('%s answered %d%s.', $url, $status, \is_string($body['error'] ?? null) ? ' ' . $body['error'] : ''));
        }

        return $body;
    }
}
