<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\EventListener\Jwt;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Operations;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\ResourceMetadataCollection;
use Lexik\Bundle\JWTAuthenticationBundle\Event\JWTExpiredEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Event\JWTInvalidEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Exception\InvalidTokenException;
use Lexik\Bundle\JWTAuthenticationBundle\Security\Http\Cookie\JWTCookieProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\DataCollector\CwaCollectorData;
use Silverback\ApiComponentsBundle\EventListener\Jwt\JWTClearTokenListener;
use Silverback\ApiComponentsBundle\Mercure\MercureAuthorization;
use Silverback\ApiComponentsBundle\Security\Session\IdleTimeout;
use Silverback\ApiComponentsBundle\Security\Session\SessionEndedException;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;

class JWTClearTokenListenerTest extends TestCase
{
    private const string MERCURE_COOKIE = '__Secure-mercure_access_token';

    /**
     * @return iterable<string, array{array<string, string>, list<string>}>
     */
    public static function failedMeRequestCookies(): iterable
    {
        yield 'no cookies' => [[], []];
        yield 'only the JWT cookie' => [['api_components' => 'jwt'], ['api_components', self::MERCURE_COOKIE]];
        yield 'only the mercure cookie' => [[self::MERCURE_COOKIE => 'token'], [self::MERCURE_COOKIE]];
        yield 'both cookies' => [['api_components' => 'jwt', self::MERCURE_COOKIE => 'token'], ['api_components', self::MERCURE_COOKIE]];
        yield 'an unrelated cookie' => [['other' => 'value'], []];
    }

    /**
     * @param array<string, string> $requestCookies
     * @param list<string>          $expectedCookies
     */
    #[DataProvider('failedMeRequestCookies')]
    public function test_a_failed_me_request_clears_the_cookies_it_carries(array $requestCookies, array $expectedCookies): void
    {
        $response = new Response('', Response::HTTP_UNAUTHORIZED);
        $this->buildListener()->onKernelResponse($this->makeResponseEvent($this->makeMeRequest($requestCookies), $response));

        self::assertSame($expectedCookies, $this->cookieNames($response));
        foreach ($response->headers->getCookies() as $cookie) {
            self::assertTrue($cookie->isCleared());
        }
    }

    public function test_a_successful_me_request_clears_nothing(): void
    {
        $response = new Response();
        $this->buildListener()->onKernelResponse($this->makeResponseEvent($this->makeMeRequest(['api_components' => 'jwt', self::MERCURE_COOKIE => 'token']), $response));

        self::assertSame([], $this->cookieNames($response));
    }

    public function test_a_failed_request_to_another_operation_clears_nothing(): void
    {
        $request = $this->makeMeRequest(['api_components' => 'jwt', self::MERCURE_COOKIE => 'token']);
        $request->attributes->set('_api_operation_name', 'user_get');
        $response = new Response('', Response::HTTP_UNAUTHORIZED);
        $this->buildListener()->onKernelResponse($this->makeResponseEvent($request, $response));

        self::assertSame([], $this->cookieNames($response));
    }

    public function test_a_failed_request_to_a_plain_symfony_route_clears_nothing(): void
    {
        $response = new Response('', Response::HTTP_UNAUTHORIZED);
        $this->buildListener()->onKernelResponse($this->makeResponseEvent(new Request(cookies: ['api_components' => 'jwt', self::MERCURE_COOKIE => 'token']), $response));

        self::assertSame([], $this->cookieNames($response));
    }

    public function test_the_operation_api_platform_already_resolved_decides_whether_a_failed_request_was_to_me(): void
    {
        $request = $this->makeMeRequest(['api_components' => 'jwt']);
        $request->attributes->set('_api_operation', new Get());
        $response = new Response('', Response::HTTP_UNAUTHORIZED);
        $this->buildListener()->onKernelResponse($this->makeResponseEvent($request, $response));

        self::assertSame([], $this->cookieNames($response));
    }

    public function test_a_failed_me_sub_request_clears_nothing(): void
    {
        $response = new Response('', Response::HTTP_UNAUTHORIZED);
        $event = new ResponseEvent($this->createStub(HttpKernelInterface::class), $this->makeMeRequest([self::MERCURE_COOKIE => 'token']), HttpKernelInterface::SUB_REQUEST, $response);
        $this->buildListener()->onKernelResponse($event);

        self::assertSame([], $this->cookieNames($response));
    }

    public function test_an_expired_jwt_clears_the_jwt_and_mercure_cookies(): void
    {
        $response = new Response();
        $this->buildListener()->onJwtExpired(new JWTExpiredEvent(new AuthenticationException(), $response));

        self::assertSame(['api_components', self::MERCURE_COOKIE], $this->cookieNames($response));
    }

    public function test_an_invalid_jwt_clears_the_jwt_and_mercure_cookies(): void
    {
        $response = new Response();
        $this->buildListener()->onJwtInvalid(new JWTInvalidEvent(new AuthenticationException(), $response));

        self::assertSame(['api_components', self::MERCURE_COOKIE], $this->cookieNames($response));
    }

    /**
     * @return iterable<string, array{SessionEndedException, string}>
     */
    public static function endedSessions(): iterable
    {
        yield 'an idle session' => [SessionEndedException::idle(), IdleTimeout::REASON];
        yield 'a revoked session' => [SessionEndedException::revoked(), IdleTimeout::REVOKED_REASON];
    }

    #[DataProvider('endedSessions')]
    public function test_a_jwt_whose_session_ended_is_a_private_problem_naming_the_reason_that_clears_the_cookies(SessionEndedException $ended, string $reason): void
    {
        $event = new JWTInvalidEvent(new InvalidTokenException('Invalid JWT Token', 0, $ended->asDecodeFailure()), new Response('', Response::HTTP_UNAUTHORIZED));

        $this->buildListener()->onJwtInvalid($event);

        $response = $event->getResponse();
        self::assertInstanceOf(Response::class, $response);
        self::assertSame(
            [401, 'application/problem+json', 'no-store, private', ['title' => 'An error occurred', 'status' => 401, 'detail' => SessionEndedException::DETAILS[$reason], 'reason' => $reason]],
            [$response->getStatusCode(), $response->headers->get('Content-Type'), $response->headers->get('Cache-Control'), json_decode((string) $response->getContent(), true)],
        );
        self::assertSame(['api_components', self::MERCURE_COOKIE], $this->cookieNames($response));
    }

    public function test_an_invalid_jwt_with_no_ended_session_keeps_its_response(): void
    {
        $response = new Response('invalid', Response::HTTP_UNAUTHORIZED);
        $event = new JWTInvalidEvent(new InvalidTokenException('Invalid JWT Token', 0, new \RuntimeException()), $response);

        $this->buildListener()->onJwtInvalid($event);

        self::assertSame($response, $event->getResponse());
        self::assertSame('invalid', $response->getContent());
    }

    public function test_an_expired_jwt_is_recorded_as_a_cleared_cookie_for_the_profiler(): void
    {
        $collectorData = new CwaCollectorData();
        $this->buildListener($collectorData)->onJwtExpired(new JWTExpiredEvent(new AuthenticationException(), new Response()));

        self::assertTrue($collectorData->isJwtCookieCleared());
    }

    public function test_an_invalid_jwt_is_recorded_as_a_cleared_cookie_for_the_profiler(): void
    {
        $collectorData = new CwaCollectorData();
        $this->buildListener($collectorData)->onJwtInvalid(new JWTInvalidEvent(new AuthenticationException(), new Response()));

        self::assertTrue($collectorData->isJwtCookieCleared());
    }

    public function test_a_failed_me_request_is_not_recorded_as_a_cleared_cookie_for_the_profiler(): void
    {
        $collectorData = new CwaCollectorData();
        $this->buildListener($collectorData)->onKernelResponse($this->makeResponseEvent($this->makeMeRequest(['api_components' => 'jwt']), new Response('', Response::HTTP_UNAUTHORIZED)));

        self::assertFalse($collectorData->isJwtCookieCleared());
    }

    public function test_a_failed_me_request_on_a_host_with_no_mercure_cookie_clears_only_the_jwt_cookie(): void
    {
        $response = new Response('', Response::HTTP_UNAUTHORIZED);
        $this->buildListener(mercureCookie: false)->onKernelResponse($this->makeResponseEvent($this->makeMeRequest(['api_components' => 'jwt', self::MERCURE_COOKIE => 'token']), $response));

        self::assertSame(['api_components'], $this->cookieNames($response));
    }

    public function test_an_expired_jwt_on_a_host_with_no_mercure_cookie_clears_only_the_jwt_cookie(): void
    {
        $response = new Response();
        $this->buildListener(mercureCookie: false)->onJwtExpired(new JWTExpiredEvent(new AuthenticationException(), $response));

        self::assertSame(['api_components'], $this->cookieNames($response));
    }

    private function buildListener(?CwaCollectorData $collectorData = null, bool $mercureCookie = true): JWTClearTokenListener
    {
        $mercure = $this->createStub(MercureAuthorization::class);
        $mercure->method('getClearAuthorizationCookie')->willReturn($mercureCookie ? Cookie::create(self::MERCURE_COOKIE, null, 1, '/.well-known/mercure') : null);

        $metadataFactory = $this->createStub(ResourceMetadataCollectionFactoryInterface::class);
        $metadataFactory->method('create')->willReturn(new ResourceMetadataCollection(User::class, [
            (new ApiResource())->withOperations(new Operations([
                'user_get' => new Get(name: 'user_get'),
                'user_me' => new Get(name: 'user_me', extraProperties: ['silverback_me' => true]),
            ])),
        ]));

        return new JWTClearTokenListener(new JWTCookieProvider('api_components'), $mercure, $metadataFactory, $collectorData);
    }

    /**
     * @param array<string, string> $cookies
     */
    private function makeMeRequest(array $cookies): Request
    {
        $request = new Request(cookies: $cookies);
        $request->attributes->set('_api_resource_class', User::class);
        $request->attributes->set('_api_operation_name', 'user_me');

        return $request;
    }

    private function makeResponseEvent(Request $request, Response $response): ResponseEvent
    {
        return new ResponseEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, $response);
    }

    /**
     * @return list<string>
     */
    private function cookieNames(Response $response): array
    {
        return array_map(static fn (Cookie $cookie): string => $cookie->getName(), $response->headers->getCookies());
    }
}
