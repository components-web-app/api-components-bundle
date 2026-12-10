<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Mcp;

use Mcp\Server\Transport\StreamableHttpTransport;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Silverback\ApiComponentsBundle\Mcp\DnsRebindingHosts;

#[CoversClass(DnsRebindingHosts::class)]
final class DnsRebindingHostsTest extends TestCase
{
    /**
     * @return iterable<string, array{?string, list<string>|false|null, list<string>|false|null}>
     */
    public static function hosts(): iterable
    {
        yield 'the api origin alone' => ['https://api.example.com', null, ['api.example.com']];
        yield 'the api origin without its port' => ['https://api.example.com:8443', null, ['api.example.com']];
        yield 'an IPv6 api origin in brackets' => ['http://[::1]:8000', null, ['[::1]']];
        yield 'the application hosts after the api origin' => ['https://api.example.com', ['www.example.com', 'b.example.com'], ['api.example.com', 'www.example.com', 'b.example.com']];
        yield 'the api origin once' => ['https://api.example.com', ['api.example.com', 'b.example.com'], ['api.example.com', 'b.example.com']];
        yield 'an empty application list' => ['https://api.example.com', [], ['api.example.com']];
        yield 'the protection switched off by the application' => ['https://api.example.com', false, false];
        yield 'no api origin keeps the default' => [null, null, null];
        yield 'no api origin keeps the application hosts' => [null, ['www.example.com'], ['www.example.com']];
        yield 'an api origin with no host' => ['api.example.com', ['www.example.com'], ['www.example.com']];
        yield 'an api origin that is not a URL' => ['http://:80', null, null];
    }

    /**
     * @param list<string>|false|null $applicationHosts
     * @param list<string>|false|null $expected
     */
    #[DataProvider('hosts')]
    public function test_the_api_origin_host_is_allowed_with_the_application_hosts(?string $apiOrigin, array|false|null $applicationHosts, array|false|null $expected): void
    {
        self::assertSame($expected, (new DnsRebindingHosts($apiOrigin))->allowedHosts($applicationHosts));
    }

    /**
     * @return iterable<string, array{?string, list<string>|false|null, string, int}>
     */
    public static function requests(): iterable
    {
        yield 'the api origin' => ['https://api.example.com', null, 'api.example.com', 200];
        yield 'the api origin with a port' => ['https://api.example.com', null, 'API.example.com:8443', 200];
        yield 'an application host' => ['https://api.example.com', ['www.example.com'], 'www.example.com', 200];
        yield 'another host' => ['https://api.example.com', ['www.example.com'], 'other.example.com', 403];
        yield 'localhost once a host is allowed' => ['https://api.example.com', null, 'localhost', 403];
        yield 'localhost with no api origin' => [null, null, 'localhost', 200];
        yield 'another host with no api origin' => [null, null, 'other.example.com', 403];
        yield 'any host with the protection off' => ['https://api.example.com', false, 'other.example.com', 200];
    }

    /**
     * @param list<string>|false|null $applicationHosts
     */
    #[DataProvider('requests')]
    public function test_the_middleware_factory_protects_the_allowed_hosts(?string $apiOrigin, array|false|null $applicationHosts, string $host, int $status): void
    {
        $factory = (new DnsRebindingHosts($apiOrigin))->middlewareFactory($applicationHosts, []);

        self::assertSame($status, self::handle($factory->create(), new ServerRequest('POST', 'https://' . $host . '/mcp', ['Host' => $host]))->getStatusCode());
    }

    public function test_the_middleware_factory_keeps_the_application_origins(): void
    {
        $factory = (new DnsRebindingHosts('https://api.example.com'))->middlewareFactory(null, ['https://app.example.com']);
        $request = new ServerRequest('POST', 'https://api.example.com/mcp', ['Host' => 'api.example.com']);

        self::assertSame(200, self::handle($factory->create(), $request->withHeader('Origin', 'https://app.example.com'))->getStatusCode());
        self::assertSame(403, self::handle($factory->create(), $request->withHeader('Origin', 'https://evil.example.com'))->getStatusCode());
    }

    /**
     * @param list<MiddlewareInterface>|null $middleware
     */
    private static function handle(?array $middleware, ServerRequestInterface $request): ResponseInterface
    {
        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response(200);
            }
        };
        foreach (array_reverse($middleware ?? StreamableHttpTransport::defaultMiddleware()) as $layer) {
            $handler = new class($layer, $handler) implements RequestHandlerInterface {
                public function __construct(private readonly MiddlewareInterface $layer, private readonly RequestHandlerInterface $next)
                {
                }

                public function handle(ServerRequestInterface $request): ResponseInterface
                {
                    return $this->layer->process($request, $this->next);
                }
            };
        }

        return $handler->handle($request);
    }
}
