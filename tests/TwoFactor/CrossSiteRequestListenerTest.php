<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\TwoFactor;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Security\Session\SignOutEverywhereAction;
use Silverback\ApiComponentsBundle\TwoFactor\EventListener\CrossSiteRequestListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class CrossSiteRequestListenerTest extends TestCase
{
    public function test_a_cross_site_two_factor_post_without_a_json_content_type_is_refused_before_anything_else(): void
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

    #[DataProvider('sessionRoutes')]
    public function test_a_cross_site_sign_out_everywhere_without_a_json_content_type_is_refused(string $route): void
    {
        $event = self::event(self::request(route: $route));

        (new CrossSiteRequestListener())->onKernelRequest($event);

        self::assertSame(403, $event->getResponse()?->getStatusCode());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function sessionRoutes(): iterable
    {
        yield 'signing yourself out everywhere' => [SignOutEverywhereAction::SELF_ROUTE];
        yield 'signing another user out everywhere' => [SignOutEverywhereAction::USER_ROUTE];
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
        yield 'another route' => [self::request(route: 'api_components_login')];
        yield 'no route' => [self::request(route: null)];
        yield 'a sub-request' => [self::request(), HttpKernelInterface::SUB_REQUEST];
    }

    private static function request(string $method = 'POST', ?string $route = 'api_components_two_factor_reset', ?string $site = 'cross-site', ?string $contentType = 'text/plain'): Request
    {
        $request = Request::create('https://example.com/2fa/reset/1', $method);
        if (null !== $route) {
            $request->attributes->set('_route', $route);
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
