<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\EventListener\Http;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Action\Sso\SsoRouteLoader;
use Silverback\ApiComponentsBundle\EventListener\Http\SecurityHeadersListener;
use Silverback\ApiComponentsBundle\Mcp\SignIn\SignInRouteLoader;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

#[CoversClass(SecurityHeadersListener::class)]
final class SecurityHeadersListenerTest extends TestCase
{
    private const array NOT_FRAMED = [
        'x-content-type-options' => 'nosniff',
        'content-security-policy' => "frame-ancestors 'none'",
        'x-frame-options' => 'DENY',
    ];

    public static function responses(): iterable
    {
        yield 'JSON from an application route' => ['app_route', 'application/json', self::NOT_FRAMED];
        yield 'JSON-LD from an API Platform operation' => ['_api_/_/pages{._format}_get_collection', 'application/ld+json; charset=utf-8', self::NOT_FRAMED];
        yield 'a response with no content type' => [null, null, self::NOT_FRAMED];
        yield 'plain text' => ['app_route', 'text/plain; charset=UTF-8', self::NOT_FRAMED];
        yield 'HTML from an application route' => ['app_route', 'text/html; charset=UTF-8', ['x-content-type-options' => 'nosniff']];
        yield 'HTML in capitals from an unnamed route' => [null, ' TEXT/HTML ;charset=UTF-8', ['x-content-type-options' => 'nosniff']];
        yield 'XHTML from an application route' => ['app_route', 'application/xhtml+xml', ['x-content-type-options' => 'nosniff']];
        yield 'HTML from a bundle route' => ['api_components_health', 'text/html; charset=UTF-8', self::NOT_FRAMED];
        yield 'HTML from a route that only contains the bundle prefix' => ['app_api_components_page', 'text/html', ['x-content-type-options' => 'nosniff']];
        yield 'the assistant authorization' => [SignInRouteLoader::AUTHORIZE, 'text/plain; charset=UTF-8', self::NOT_FRAMED + ['referrer-policy' => 'no-referrer']];
        yield 'the assistant consent request' => [SignInRouteLoader::REQUEST, 'application/json', self::NOT_FRAMED + ['referrer-policy' => 'no-referrer']];
        yield 'the assistant consent decision' => [SignInRouteLoader::DECISION, 'application/json', self::NOT_FRAMED + ['referrer-policy' => 'no-referrer']];
        yield 'the assistant token' => [SignInRouteLoader::TOKEN, 'application/json', self::NOT_FRAMED + ['referrer-policy' => 'no-referrer']];
        yield 'the email verification link' => ['api_components_verify_email', 'text/html; charset=UTF-8', self::NOT_FRAMED + ['referrer-policy' => 'no-referrer']];
        yield 'the new email confirmation link' => ['api_components_confirm_email', 'text/html; charset=UTF-8', self::NOT_FRAMED + ['referrer-policy' => 'no-referrer']];
        yield 'the SSO start' => [SsoRouteLoader::START, 'text/html; charset=UTF-8', self::NOT_FRAMED + ['referrer-policy' => 'no-referrer']];
        yield 'the SSO callback' => [SsoRouteLoader::CALLBACK, 'text/html; charset=UTF-8', self::NOT_FRAMED + ['referrer-policy' => 'no-referrer']];
        yield 'the SSO link start' => [SsoRouteLoader::LINK, 'application/json', self::NOT_FRAMED + ['referrer-policy' => 'no-referrer']];
        yield 'the SSO reauthentication start' => [SsoRouteLoader::REAUTHENTICATE, 'application/json', self::NOT_FRAMED + ['referrer-policy' => 'no-referrer']];
        yield 'the SSO identities, whose URL carries no secret' => [SsoRouteLoader::IDENTITIES, 'application/json', self::NOT_FRAMED];
        yield 'the assistant connections, whose URL carries no secret' => [SignInRouteLoader::CONNECTIONS, 'application/json', self::NOT_FRAMED];
    }

    /**
     * @param array<string, string> $expected
     */
    #[DataProvider('responses')]
    public function test_the_headers_set_on_a_main_response(?string $route, ?string $contentType, array $expected): void
    {
        $response = new Response('body', 200, null === $contentType ? [] : ['Content-Type' => $contentType]);

        $this->dispatch($response, $route);

        self::assertSame($expected, self::securityHeaders($response));
    }

    public function test_a_header_already_on_the_response_is_kept(): void
    {
        $preset = [
            'x-content-type-options' => 'application-value',
            'content-security-policy' => "default-src 'self'",
            'x-frame-options' => 'SAMEORIGIN',
            'referrer-policy' => 'same-origin',
        ];
        $response = new Response('{}', 200, ['Content-Type' => 'application/json'] + $preset);

        $this->dispatch($response, SignInRouteLoader::AUTHORIZE);

        self::assertSame($preset, self::securityHeaders($response));
    }

    public function test_only_a_missing_header_is_added(): void
    {
        $response = new Response('{}', 200, ['Content-Type' => 'application/json', 'X-Frame-Options' => 'SAMEORIGIN']);

        $this->dispatch($response, 'api_components_verify_email');

        self::assertSame([
            'x-content-type-options' => 'nosniff',
            'content-security-policy' => "frame-ancestors 'none'",
            'x-frame-options' => 'SAMEORIGIN',
            'referrer-policy' => 'no-referrer',
        ], self::securityHeaders($response));
    }

    public function test_a_streamed_response_is_never_sniffed(): void
    {
        $response = new StreamedResponse(static function (): void {}, 200, ['Content-Type' => 'image/png']);

        $this->dispatch($response, '_api_/dummy_uploadables/{id}/download/{property}_get');

        self::assertSame(self::NOT_FRAMED, self::securityHeaders($response));
    }

    public function test_a_sub_request_response_is_left_alone(): void
    {
        $response = new Response('{}', 200, ['Content-Type' => 'application/json']);

        $this->dispatch($response, SignInRouteLoader::AUTHORIZE, HttpKernelInterface::SUB_REQUEST);

        self::assertSame([], self::securityHeaders($response));
    }

    public function test_a_route_name_that_is_not_text_counts_as_no_route(): void
    {
        $response = new Response('<p>x</p>', 200, ['Content-Type' => 'text/html']);
        $request = new Request();
        $request->attributes->set('_route', ['api_components_verify_email']);

        (new SecurityHeadersListener())->onKernelResponse(new ResponseEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, $response));

        self::assertSame(['x-content-type-options' => 'nosniff'], self::securityHeaders($response));
    }

    public function test_the_secret_url_routes_are_the_bundles_own(): void
    {
        foreach (SecurityHeadersListener::SECRET_URL_ROUTES as $route) {
            self::assertStringStartsWith(SecurityHeadersListener::BUNDLE_ROUTE_PREFIX, $route);
        }
        self::assertSame([
            'api_components_assistant_authorize',
            'api_components_assistant_request',
            'api_components_assistant_decision',
            'api_components_assistant_token',
            'api_components_sso_start',
            'api_components_sso_callback',
            'api_components_sso_link',
            'api_components_sso_reauthenticate',
            'api_components_verify_email',
            'api_components_confirm_email',
        ], SecurityHeadersListener::SECRET_URL_ROUTES);
    }

    public function test_the_listener_runs_on_every_response_after_the_content_type_is_decided(): void
    {
        $container = new ContainerBuilder();
        (new PhpFileLoader($container, new FileLocator(__DIR__ . '/../../../src/Resources/config')))->load('services.php');
        $definition = $container->getDefinition('silverback.api_components.event_listener.http.security_headers');

        self::assertSame(SecurityHeadersListener::class, $definition->getClass());
        self::assertSame([['event' => ResponseEvent::class, 'priority' => -200, 'method' => 'onKernelResponse']], $definition->getTag('kernel.event_listener'));
    }

    private function dispatch(Response $response, ?string $route, int $type = HttpKernelInterface::MAIN_REQUEST): void
    {
        $request = new Request();
        if (null !== $route) {
            $request->attributes->set('_route', $route);
        }

        (new SecurityHeadersListener())->onKernelResponse(new ResponseEvent($this->createStub(HttpKernelInterface::class), $request, $type, $response));
    }

    /**
     * @return array<string, string>
     */
    private static function securityHeaders(Response $response): array
    {
        $headers = [];
        foreach (['x-content-type-options', 'content-security-policy', 'x-frame-options', 'referrer-policy'] as $name) {
            if ($response->headers->has($name)) {
                $headers[$name] = (string) $response->headers->get($name);
            }
        }

        return $headers;
    }
}
