<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\HttpCache;

use ApiPlatform\HttpCache\SouinPurger;
use ApiPlatform\HttpCache\VarnishXKeyPurger;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Exception\HttpCachePurgeAllFailedException;
use Silverback\ApiComponentsBundle\HttpCache\HttpCachePurgeAll;
use Silverback\ApiComponentsBundle\HttpCache\Warm\HttpCacheWarmDispatcher;
use Silverback\ApiComponentsBundle\Message\WarmHttpCacheMessage;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpClient\ScopingHttpClient;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

class HttpCachePurgeAllTest extends TestCase
{
    private const string SOUIN_URL = 'http://localhost:2019/souin-api/souin';

    private array $requests = [];

    public function test_it_sends_a_purge_to_the_souin_flush_endpoint_of_the_invalidation_url(): void
    {
        $purgeAll = new HttpCachePurgeAll(new SouinPurger([]), [$this->invalidationClient(self::SOUIN_URL)]);

        self::assertTrue($purgeAll->canPurgeAll());
        $purgeAll->purgeAll();

        self::assertSame([['PURGE', 'http://localhost:2019/souin-api/souin/flush']], $this->sentRequests());
    }

    public function test_a_trailing_slash_on_the_invalidation_url_does_not_double_the_slash(): void
    {
        $purgeAll = new HttpCachePurgeAll(new SouinPurger([]), [$this->invalidationClient(self::SOUIN_URL . '/')]);

        $purgeAll->purgeAll();

        self::assertSame([['PURGE', 'http://localhost:2019/souin-api/souin/flush']], $this->sentRequests());
    }

    public function test_it_purges_all_at_every_configured_invalidation_url(): void
    {
        $purgeAll = new HttpCachePurgeAll(new SouinPurger([]), [
            $this->invalidationClient(self::SOUIN_URL),
            $this->invalidationClient('http://other-cache:2019/souin-api/souin'),
        ]);

        $purgeAll->purgeAll();

        self::assertSame([
            ['PURGE', 'http://localhost:2019/souin-api/souin/flush'],
            ['PURGE', 'http://other-cache:2019/souin-api/souin/flush'],
        ], $this->sentRequests());
    }

    public function test_purging_all_carries_the_invalidation_clients_request_options(): void
    {
        $purgeAll = new HttpCachePurgeAll(new SouinPurger([]), [
            $this->invalidationClient(self::SOUIN_URL, ['headers' => ['X-Cache-Token' => 'secret']]),
        ]);

        $purgeAll->purgeAll();

        self::assertCount(1, $this->requests);
        self::assertContains('X-Cache-Token: secret', $this->requests[0]['options']['headers']);
    }

    public function test_a_subclass_of_the_souin_purger_can_purge_all(): void
    {
        $purger = new class([]) extends SouinPurger {
        };
        $purgeAll = new HttpCachePurgeAll($purger, [$this->invalidationClient(self::SOUIN_URL)]);

        self::assertTrue($purgeAll->canPurgeAll());
        $purgeAll->purgeAll();

        self::assertCount(1, $this->requests);
    }

    public function test_it_sends_nothing_and_reports_unsupported_for_a_non_souin_purger(): void
    {
        $purgeAll = new HttpCachePurgeAll(new VarnishXKeyPurger([]), [$this->invalidationClient(self::SOUIN_URL)]);

        self::assertFalse($purgeAll->canPurgeAll());
        $purgeAll->purgeAll();

        self::assertSame([], $this->requests);
    }

    public function test_it_sends_nothing_and_reports_unsupported_when_no_purger_is_configured(): void
    {
        $purgeAll = new HttpCachePurgeAll(null, [$this->invalidationClient(self::SOUIN_URL)]);

        self::assertFalse($purgeAll->canPurgeAll());
        $purgeAll->purgeAll();

        self::assertSame([], $this->requests);
    }

    public function test_it_reports_unsupported_when_no_invalidation_url_is_known(): void
    {
        $purgeAll = new HttpCachePurgeAll(new SouinPurger([]), []);

        self::assertFalse($purgeAll->canPurgeAll());
    }

    public function test_a_200_response_is_a_successful_purge_all(): void
    {
        $purgeAll = new HttpCachePurgeAll(new SouinPurger([]), [
            $this->invalidationClient(self::SOUIN_URL, [], new MockResponse('', ['http_code' => 200])),
        ]);

        $purgeAll->purgeAll();

        self::assertCount(1, $this->requests);
    }

    public function test_a_redirect_response_is_reported_as_a_failure(): void
    {
        $purgeAll = new HttpCachePurgeAll(new SouinPurger([]), [
            $this->invalidationClient(self::SOUIN_URL, ['max_redirects' => 0], new MockResponse('', ['http_code' => 300])),
        ]);

        $this->expectException(HttpCachePurgeAllFailedException::class);
        $this->expectExceptionMessage('responded with 300');

        $purgeAll->purgeAll();
    }

    public function test_a_non_2xx_response_is_reported_as_a_failure(): void
    {
        $purgeAll = new HttpCachePurgeAll(new SouinPurger([]), [
            $this->invalidationClient(self::SOUIN_URL, [], new MockResponse('', ['http_code' => 404])),
        ]);

        $this->expectException(HttpCachePurgeAllFailedException::class);
        $this->expectExceptionMessage('http://localhost:2019/souin-api/souin/flush');

        $purgeAll->purgeAll();
    }

    public function test_an_unreachable_cache_is_reported_as_a_failure(): void
    {
        $purgeAll = new HttpCachePurgeAll(new SouinPurger([]), [
            $this->invalidationClient(self::SOUIN_URL, [], new MockResponse('', ['error' => 'Connection refused'])),
        ]);

        $this->expectException(HttpCachePurgeAllFailedException::class);
        $this->expectExceptionMessage('Connection refused');

        $purgeAll->purgeAll();
    }

    public function test_a_successful_purge_all_dispatches_the_warm_after_every_invalidation_url_is_purged(): void
    {
        $dispatched = [];
        $purgeAll = new HttpCachePurgeAll(new SouinPurger([]), [
            $this->invalidationClient(self::SOUIN_URL),
            $this->invalidationClient('http://other-cache:2019/souin-api/souin'),
        ], new HttpCacheWarmDispatcher($this->bus($dispatched)));

        $purgeAll->purgeAll();

        self::assertCount(2, $this->requests);
        self::assertEquals([new WarmHttpCacheMessage('gzip'), new WarmHttpCacheMessage('br')], $dispatched);
    }

    public function test_a_failed_purge_all_dispatches_no_warm(): void
    {
        $dispatched = [];
        $purgeAll = new HttpCachePurgeAll(new SouinPurger([]), [
            $this->invalidationClient(self::SOUIN_URL, [], new MockResponse('', ['http_code' => 500])),
        ], new HttpCacheWarmDispatcher($this->bus($dispatched)));

        try {
            $purgeAll->purgeAll();
            self::fail('Purging all should have failed');
        } catch (HttpCachePurgeAllFailedException) {
        }

        self::assertSame([], $dispatched);
    }

    public function test_a_purge_all_that_cannot_run_dispatches_no_warm(): void
    {
        $dispatched = [];
        $purgeAll = new HttpCachePurgeAll(new VarnishXKeyPurger([]), [$this->invalidationClient(self::SOUIN_URL)], new HttpCacheWarmDispatcher($this->bus($dispatched)));

        $purgeAll->purgeAll();

        self::assertSame([], $dispatched);
    }

    /**
     * @param list<object> $dispatched
     */
    private function bus(array &$dispatched): MessageBusInterface
    {
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static function (object $message) use (&$dispatched): Envelope {
            $dispatched[] = $message;

            return new Envelope($message);
        });

        return $bus;
    }

    /**
     * @return array{url: string, client: ScopingHttpClient}
     */
    private function invalidationClient(string $url, array $requestOptions = [], ?MockResponse $response = null): array
    {
        $mock = new MockHttpClient(function (string $method, string $requestUrl, array $options) use ($response): MockResponse {
            $this->requests[] = ['method' => $method, 'url' => $requestUrl, 'options' => $options];

            return $response ?? new MockResponse('', ['http_code' => 204]);
        });

        return ['url' => $url, 'client' => ScopingHttpClient::forBaseUri($mock, $url, $requestOptions)];
    }

    private function sentRequests(): array
    {
        return array_map(static fn (array $request) => [$request['method'], $request['url']], $this->requests);
    }
}
