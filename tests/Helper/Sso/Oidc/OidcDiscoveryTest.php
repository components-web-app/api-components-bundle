<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Helper\Sso\Oidc;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Silverback\ApiComponentsBundle\Exception\ProviderException;
use Silverback\ApiComponentsBundle\Helper\Sso\Oidc\OidcConfiguration;
use Silverback\ApiComponentsBundle\Helper\Sso\Oidc\OidcDiscovery;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpClient\RetryableHttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class OidcDiscoveryTest extends TestCase
{
    private const string ISSUER = 'https://idp.example.org/realms/acme';

    /** @var list<array{string, string, array<string, mixed>}> */
    private array $requests = [];

    /** @var list<MockResponse> */
    private array $responses = [];

    private ArrayAdapter $cache;

    /** @var list<array{string, string, array<string, mixed>}> */
    private array $logs = [];

    protected function setUp(): void
    {
        $this->cache = new ArrayAdapter();
    }

    public function test_the_document_at_the_well_known_path_is_read_and_cached_for_an_hour(): void
    {
        $this->responses = [self::json(self::document())];
        $discovery = $this->discovery();

        $configuration = $discovery->configuration(self::ISSUER);

        self::assertEquals(new OidcConfiguration(self::ISSUER, 'https://idp.example.org/auth', 'https://idp.example.org/token', 'https://idp.example.org/certs'), $configuration);
        self::assertEquals($configuration, $discovery->configuration(self::ISSUER));
        self::assertCount(1, $this->requests);
        [$method, $url, $options] = $this->requests[0];
        self::assertSame(['GET', 'https://idp.example.org/realms/acme/.well-known/openid-configuration'], [$method, $url]);
        self::assertEquals([OidcDiscovery::TIMEOUT, OidcDiscovery::TIMEOUT], [$options['timeout'], $options['max_duration']]);
        self::assertContains('Accept: application/json', $options['headers']);
        self::assertSame([], $this->logs);
        self::assertSame(self::document(), $this->cachedEntry());
        self::assertSame(OidcDiscovery::LIFETIME, $this->cachedLifetime());
    }

    public function test_a_trailing_slash_on_the_issuer_is_not_doubled_in_the_url(): void
    {
        self::assertSame('https://idp.example.org/.well-known/openid-configuration', OidcDiscovery::url('https://idp.example.org/'));
        self::assertSame('https://idp.example.org/.well-known/openid-configuration', OidcDiscovery::url('https://idp.example.org'));
    }

    /**
     * @return iterable<string, array{\Closure(): MockResponse, string}>
     */
    public static function failures(): iterable
    {
        yield 'a 503' => [static fn (): MockResponse => new MockResponse('', ['http_code' => 503]), 'is not the discovery document of'];
        yield 'not JSON' => [static fn (): MockResponse => new MockResponse('<html>', ['response_headers' => ['content-type' => 'text/html']]), 'could not be read.'];
        yield 'an unreachable host' => [static fn (): MockResponse => new MockResponse('', ['error' => 'Could not resolve host']), 'could not be read.'];
        yield 'another issuer' => [static fn (): MockResponse => self::json(['issuer' => 'https://evil.example.org'] + self::document()), 'is not the discovery document of'];
    }

    /**
     * @param \Closure(): MockResponse $response
     */
    #[DataProvider('failures')]
    public function test_a_failed_discovery_is_logged_and_remembered_for_a_minute(\Closure $response, string $message): void
    {
        $this->responses = [$response()];
        $discovery = $this->discovery();

        try {
            $discovery->configuration(self::ISSUER);
            self::fail('The discovery succeeded.');
        } catch (ProviderException $exception) {
            self::assertStringContainsString($message, $exception->getMessage());
        }

        self::assertCount(1, $this->logs);
        self::assertSame(['error', 'The OpenID Connect discovery of {issuer} failed: {message}'], [$this->logs[0][0], $this->logs[0][1]]);
        self::assertSame(self::ISSUER, $this->logs[0][2]['issuer']);
        self::assertSame(['failed' => true], $this->cachedEntry());
        self::assertSame(OidcDiscovery::FAILURE_LIFETIME, $this->cachedLifetime());

        $this->expectException(ProviderException::class);
        $this->expectExceptionMessage('The discovery document of https://idp.example.org/realms/acme failed to load less than 60 seconds ago.');
        try {
            $discovery->configuration(self::ISSUER);
        } finally {
            self::assertCount(1, $this->requests);
            self::assertCount(1, $this->logs);
        }
    }

    public function test_an_unreadable_cache_entry_is_fetched_again(): void
    {
        $item = $this->cache->getItem('sso_oidc_' . hash('sha256', self::ISSUER));
        $this->cache->save($item->set(['issuer' => 'https://evil.example.org'] + self::document()));
        $this->responses = [self::json(self::document())];

        self::assertSame(self::ISSUER, $this->discovery()->configuration(self::ISSUER)->issuer);
        self::assertCount(1, $this->requests);
    }

    public function test_each_issuer_is_cached_on_its_own(): void
    {
        $other = 'https://other.example.org';
        $this->responses = [self::json(self::document()), self::json(['issuer' => $other] + self::document())];
        $discovery = $this->discovery();

        self::assertSame(self::ISSUER, $discovery->configuration(self::ISSUER)->issuer);
        self::assertSame($other, $discovery->configuration($other)->issuer);
    }

    public function test_a_client_that_retries_is_told_not_to(): void
    {
        $attempts = 0;
        $inner = new MockHttpClient(static function () use (&$attempts): MockResponse {
            ++$attempts;

            return new MockResponse('', ['http_code' => 503]);
        });

        try {
            (new OidcDiscovery(new RetryableHttpClient($inner, maxRetries: 3), $this->cache))->configuration(self::ISSUER);
        } catch (ProviderException) {
        }

        self::assertSame(1, $attempts);
    }

    public function test_a_client_that_refuses_the_retry_option_is_used_as_it_is(): void
    {
        $client = $this->createStub(HttpClientInterface::class);
        $client->method('withOptions')->willThrowException(new \InvalidArgumentException('Unsupported option "max_retries".'));

        self::assertSame($client, OidcDiscovery::withoutRetries($client));
    }

    private function discovery(): OidcDiscovery
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $this->requests[] = [$method, $url, $options];

            return array_shift($this->responses) ?? new MockResponse('', ['http_code' => 404]);
        });
        $logs = &$this->logs;
        $logger = new class($logs) extends AbstractLogger {
            /**
             * @param list<array{string, string, array<string, mixed>}> $logs
             */
            public function __construct(private array &$logs)
            {
            }

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->logs[] = [(string) $level, (string) $message, $context];
            }
        };

        return new OidcDiscovery($client, $this->cache, $logger);
    }

    private function cachedEntry(): mixed
    {
        return $this->cache->getItem('sso_oidc_' . hash('sha256', self::ISSUER))->get();
    }

    private function cachedLifetime(): int
    {
        $expiries = (new \ReflectionProperty(ArrayAdapter::class, 'expiries'))->getValue($this->cache);

        return (int) round(reset($expiries) - microtime(true));
    }

    /**
     * @return array<string, string>
     */
    private static function document(): array
    {
        return [
            'issuer' => self::ISSUER,
            'authorization_endpoint' => 'https://idp.example.org/auth',
            'token_endpoint' => 'https://idp.example.org/token',
            'jwks_uri' => 'https://idp.example.org/certs',
        ];
    }

    private static function json(mixed $body): MockResponse
    {
        return new MockResponse((string) json_encode($body), ['response_headers' => ['content-type' => 'application/json']]);
    }
}
