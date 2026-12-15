<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\EventListener\TwoFactor;

use Lexik\Bundle\JWTAuthenticationBundle\Security\Http\Cookie\JWTCookieProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\EventListener\TwoFactor\SessionCookieGuardListener;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorProof;
use Silverback\ApiComponentsBundle\Tests\Helper\TwoFactor\TwoFactorHarnessTrait;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class SessionCookieGuardListenerTest extends TestCase
{
    use TwoFactorHarnessTrait;

    private JWTCookieProvider $cookieProvider;

    protected function setUp(): void
    {
        $this->setUpTwoFactor();
        $this->cookieProvider = new JWTCookieProvider('api_components', 3600, 'lax', '/', 'example.com');
    }

    public function test_a_session_cookie_without_the_second_factor_for_a_user_with_two_factor_is_replaced_by_a_401_that_clears_it(): void
    {
        [$user] = $this->enrolledUser();
        $user->setEnabled(false);
        $this->entityManager->flush();
        $issued = new Response('{"ok":true}', 200);
        $issued->headers->setCookie($this->cookieProvider->createCookie(self::jwt(['id' => (string) $user->getId()])));
        $issued->headers->setCookie(Cookie::create('__Secure-mercure_access_token', 'grants'));

        $event = $this->respond($issued);

        $response = $event->getResponse();
        self::assertNotSame($issued, $response);
        self::assertSame(401, $response->getStatusCode());
        self::assertSame('Sign in again with your second factor.', self::body($response)['detail']);
        self::assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
        $cookies = $response->headers->getCookies();
        self::assertCount(1, $cookies);
        self::assertSame(['api_components', 'x.x.x', true, '/', 'example.com'], [$cookies[0]->getName(), $cookies[0]->getValue(), $cookies[0]->isCleared(), $cookies[0]->getPath(), $cookies[0]->getDomain()]);
    }

    public function test_every_other_response_is_left_alone(): void
    {
        [$user] = $this->enrolledUser();
        $plain = $this->persistUser('plain');
        $id = (string) $user->getId();
        $cases = [
            'with the second factor' => [$this->cookieProvider->createCookie(self::jwt(['id' => $id, TwoFactorProof::CLAIM => true]))],
            'a user without two-factor' => [$this->cookieProvider->createCookie(self::jwt(['id' => (string) $plain->getId()]))],
            'a cleared cookie' => [$this->cookieProvider->createCookie('x.x.x', null, 1)],
            'another cookie' => [Cookie::create('other', self::jwt(['id' => $id]))],
            'a token that is not a JWT' => [Cookie::create('api_components', 'a.b')],
            'a payload that is not JSON' => [$this->cookieProvider->createCookie('a.' . base64_encode('nope') . '.c')],
            'a payload with no id' => [$this->cookieProvider->createCookie(self::jwt(['username' => 'user']))],
            'an id that is not a string' => [$this->cookieProvider->createCookie(self::jwt(['id' => 1]))],
            'an unknown id' => [$this->cookieProvider->createCookie(self::jwt(['id' => '0198c1f0-0000-7000-8000-000000000000']))],
            'no cookie' => [],
        ];
        foreach ($cases as $case => $cookies) {
            $issued = new Response();
            foreach ($cookies as $cookie) {
                $issued->headers->setCookie($cookie);
            }
            self::assertSame($issued, $this->respond($issued)->getResponse(), $case);
        }

        $issued = new Response();
        $issued->headers->setCookie($this->cookieProvider->createCookie(self::jwt(['id' => $id])));
        self::assertSame($issued, $this->respond($issued, HttpKernelInterface::SUB_REQUEST)->getResponse());
    }

    public function test_a_payload_encoded_as_base64url_is_read(): void
    {
        [$user] = $this->enrolledUser();
        $issued = new Response();
        $issued->headers->setCookie($this->cookieProvider->createCookie('e30.' . rtrim(strtr(base64_encode((string) json_encode(['id' => (string) $user->getId(), 'n' => '>>>???'])), '+/', '-_'), '=') . '.c'));

        self::assertSame(401, $this->respond($issued)->getResponse()->getStatusCode());
    }

    private function respond(Response $response, int $type = HttpKernelInterface::MAIN_REQUEST): ResponseEvent
    {
        $event = new ResponseEvent($this->createStub(HttpKernelInterface::class), new Request(), $type, $response);
        (new SessionCookieGuardListener($this->cookieProvider, $this->requests))->onKernelResponse($event);

        return $event;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function jwt(array $payload): string
    {
        return 'e30.' . base64_encode((string) json_encode($payload)) . '.signature';
    }
}
