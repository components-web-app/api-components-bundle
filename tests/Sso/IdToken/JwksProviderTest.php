<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Sso\IdToken;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Sso\IdToken\JwksProvider;
use Silverback\ApiComponentsBundle\Sso\Provider\ProviderException;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Stub\SsoProviderStub;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class JwksProviderTest extends TestCase
{
    private const string URI = 'https://keys.example/jwks';

    private MockClock $clock;
    private ArrayAdapter $cache;
    private int $requests = 0;

    /** @var list<MockResponse|\Throwable> */
    private array $responses = [];

    /** @var list<array<string, mixed>> */
    private array $options = [];

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-09 12:00:00');
        $this->cache = new ArrayAdapter(0, true, 0, 0, $this->clock);
    }

    public function test_a_key_is_read_from_the_published_set_and_cached(): void
    {
        $this->responses = [self::jwks(), self::jwks()];
        $provider = $this->provider();

        $pem = $provider->key(self::URI, SsoProviderStub::KID);

        self::assertStringStartsWith('-----BEGIN PUBLIC KEY-----', (string) $pem);
        self::assertSame($pem, $provider->key(self::URI, SsoProviderStub::KID));
        self::assertSame(1, $this->requests);
        self::assertSame(['Accept: application/json'], $this->options[0]['headers']);
        self::assertSame(JwksProvider::TIMEOUT, (int) $this->options[0]['timeout']);
        self::assertSame(JwksProvider::TIMEOUT, (int) $this->options[0]['max_duration']);
    }

    public function test_a_key_that_is_not_an_rs256_signing_key_is_never_returned(): void
    {
        $this->responses = [self::jwks()];

        self::assertNull($this->provider()->key(self::URI, 'ignored-ec-key'));
    }

    public function test_an_unknown_key_is_refetched_only_after_the_interval(): void
    {
        $this->responses = [self::jwks(), self::jwks()];
        $provider = $this->provider();
        $provider->key(self::URI, SsoProviderStub::KID);

        $this->clock->sleep(JwksProvider::REFETCH_INTERVAL - 1);
        self::assertNull($provider->key(self::URI, 'rotated'));
        self::assertSame(1, $this->requests);

        $this->clock->sleep(1);
        self::assertNull($provider->key(self::URI, 'rotated'));
        self::assertSame(2, $this->requests);
        self::assertNull($provider->key(self::URI, 'rotated'));
        self::assertSame(2, $this->requests);
    }

    public function test_the_set_is_fetched_again_once_its_lifetime_ends(): void
    {
        $this->responses = [self::jwks(), self::jwks()];
        $provider = $this->provider();
        $provider->key(self::URI, SsoProviderStub::KID);

        $this->clock->sleep(JwksProvider::LIFETIME - 1);
        $provider->key(self::URI, SsoProviderStub::KID);
        self::assertSame(1, $this->requests);

        $this->clock->sleep(1);
        $provider->key(self::URI, SsoProviderStub::KID);
        self::assertSame(2, $this->requests);
    }

    public function test_each_uri_has_its_own_set(): void
    {
        $this->responses = [self::jwks(), new MockResponse('{"keys":[]}')];
        $provider = $this->provider();
        $provider->key(self::URI, SsoProviderStub::KID);

        self::assertNull($provider->key('https://keys.example/other', SsoProviderStub::KID));
        self::assertSame(2, $this->requests);
    }

    public function test_a_cache_entry_of_another_shape_is_replaced(): void
    {
        $this->responses = [self::jwks()];
        $item = $this->cache->getItem('sso_jwks_' . hash('sha256', self::URI));
        $this->cache->save($item->set(['fetchedAt' => '0', 'keys' => []]));

        self::assertNotNull($this->provider()->key(self::URI, SsoProviderStub::KID));
        self::assertSame(1, $this->requests);
    }

    /**
     * @return iterable<string, array{MockResponse|\Throwable}>
     */
    public static function failures(): iterable
    {
        yield 'a server error' => [new MockResponse('{"keys":[]}', ['http_code' => 500])];
        yield 'not json' => [new MockResponse('keys')];
        yield 'no keys' => [new MockResponse('{"other":[]}')];
        yield 'keys that are not a list' => [new MockResponse('{"keys":"x"}')];
        yield 'a transport error' => [new TransportException('unreachable')];
    }

    #[DataProvider('failures')]
    public function test_a_set_that_cannot_be_read_is_a_provider_error_and_is_not_cached(MockResponse|\Throwable $response): void
    {
        $this->responses = [$response, self::jwks()];
        $provider = $this->provider();

        try {
            $provider->key(self::URI, SsoProviderStub::KID);
            self::fail('No exception was thrown.');
        } catch (ProviderException $exception) {
            self::assertSame('The signing keys at https://keys.example/jwks could not be read.', $exception->getMessage());
        }
        self::assertNotNull($provider->key(self::URI, SsoProviderStub::KID));
    }

    private function provider(): JwksProvider
    {
        return new JwksProvider(new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            ++$this->requests;
            $this->options[] = $options;
            self::assertSame('GET', $method);
            $response = array_shift($this->responses);
            if ($response instanceof \Throwable) {
                throw $response;
            }

            return $response ?? new MockResponse('', ['http_code' => 404]);
        }), $this->cache, $this->clock);
    }

    private static function jwks(): MockResponse
    {
        return new MockResponse((string) json_encode(SsoProviderStub::jwks()));
    }
}
