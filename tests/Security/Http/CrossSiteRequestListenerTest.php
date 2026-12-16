<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Security\Http;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Security\Http\CrossSiteGuard;
use Silverback\ApiComponentsBundle\Security\Http\CrossSiteRequestListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class CrossSiteRequestListenerTest extends TestCase
{
    public function test_a_cross_site_post_to_a_json_only_route_without_a_json_content_type_is_refused_before_anything_else(): void
    {
        $event = self::event(self::request());

        (new CrossSiteRequestListener())->onKernelRequest($event);

        $response = $event->getResponse();
        self::assertNotNull($response);
        self::assertSame(403, $response->getStatusCode());
        self::assertSame(['title' => 'An error occurred', 'status' => 403, 'detail' => 'A cross-site request to this endpoint must send a JSON content type.', 'reason' => 'cross_site'], json_decode((string) $response->getContent(), true));
        self::assertSame('application/problem+json', $response->headers->get('Content-Type'));
        self::assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
    }

    #[DataProvider('accepted')]
    public function test_anything_else_is_left_alone(Request $request, int $type = HttpKernelInterface::MAIN_REQUEST): void
    {
        $event = self::event($request, $type);

        (new CrossSiteRequestListener())->onKernelRequest($event);

        self::assertNull($event->getResponse());
    }

    /**
     * @return iterable<string, array{0: Request, 1?: int}>
     */
    public static function accepted(): iterable
    {
        yield 'a JSON body' => [self::request(contentType: 'application/json')];
        yield 'a JSON-LD body with a charset' => [self::request(contentType: 'application/ld+json; charset=utf-8')];
        yield 'same-site' => [self::request(site: 'same-site')];
        yield 'same-origin' => [self::request(site: 'same-origin')];
        yield 'no Sec-Fetch-Site' => [self::request(site: null)];
        yield 'a GET' => [self::request(method: 'GET')];
        yield 'a route that is not JSON only' => [self::request(policy: 'other')];
        yield 'a route with no cross-site rule' => [self::request(policy: null)];
        yield 'a sub-request' => [self::request(), HttpKernelInterface::SUB_REQUEST];
    }

    private static function request(string $method = 'POST', ?string $policy = CrossSiteGuard::JSON_ONLY, ?string $site = 'cross-site', ?string $contentType = 'text/plain'): Request
    {
        $request = Request::create('https://example.com/2fa/reset/1', $method);
        if (null !== $policy) {
            $request->attributes->set(CrossSiteGuard::ROUTE_ATTRIBUTE, $policy);
        }
        if (null !== $site) {
            $request->headers->set('Sec-Fetch-Site', $site);
        }
        if (null !== $contentType) {
            $request->headers->set('Content-Type', $contentType);
        }

        return $request;
    }

    private static function event(Request $request, int $type = HttpKernelInterface::MAIN_REQUEST): RequestEvent
    {
        return new RequestEvent(new class implements HttpKernelInterface {
            public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): \Symfony\Component\HttpFoundation\Response
            {
                throw new \LogicException();
            }
        }, $request, $type);
    }
}
