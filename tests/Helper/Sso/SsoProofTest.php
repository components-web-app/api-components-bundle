<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Helper\Sso;

use Lexik\Bundle\JWTAuthenticationBundle\Security\Http\Cookie\JWTCookieProvider;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use Silverback\ApiComponentsBundle\Action\Sso\SsoRouteLoader;
use Silverback\ApiComponentsBundle\Helper\Sso\SsoProof;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\SignedTokens;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\RequestContext;

final class SsoProofTest extends TestCase
{
    private MockClock $clock;
    private RequestStack $requests;
    private SsoProof $proof;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-09 12:00:00');
        $this->requests = new RequestStack();
        $this->proof = self::proof($this->clock, $this->requests, '/_api');
    }

    public function test_the_proof_is_a_five_minute_cookie_for_the_whole_api(): void
    {
        $cookie = $this->proof->issue(self::user(), 'google');

        self::assertSame([SsoProof::COOKIE, '/_api/', 'example.com', true, true, Cookie::SAMESITE_NONE, $this->clock->now()->getTimestamp() + 300], [$cookie->getName(), $cookie->getPath(), $cookie->getDomain(), $cookie->isSecure(), $cookie->isHttpOnly(), $cookie->getSameSite(), $cookie->getExpiresTime()]);
        self::assertSame('/', self::proof($this->clock, $this->requests, '')->issue(self::user(), 'google')->getPath());
    }

    public function test_clearing_the_proof_expires_the_same_cookie(): void
    {
        $cookie = $this->proof->clear();

        self::assertSame([SsoProof::COOKIE, '', '/_api/', 'example.com', true, true, Cookie::SAMESITE_NONE, 1], [$cookie->getName(), (string) $cookie->getValue(), $cookie->getPath(), $cookie->getDomain(), $cookie->isSecure(), $cookie->isHttpOnly(), $cookie->getSameSite(), $cookie->getExpiresTime()]);
    }

    public function test_the_proof_stands_for_its_own_user_for_five_minutes_until_their_stamp_changes(): void
    {
        $user = self::user();
        $this->requests->push(self::request($this->proof->issue($user, 'google')->getValue()));

        self::assertTrue($this->proof->isProvenFor($user));
        self::assertFalse($this->proof->isProvenFor(self::user()));
        $this->clock->sleep(299);
        self::assertTrue($this->proof->isProvenFor($user));
        $this->clock->sleep(1);
        self::assertFalse($this->proof->isProvenFor($user));
    }

    public function test_a_changed_stamp_revokes_the_proof(): void
    {
        $user = self::user();
        $this->requests->push(self::request($this->proof->issue($user, 'google')->getValue()));

        $user->bumpTwoFactorStamp();

        self::assertFalse($this->proof->isProvenFor($user));
    }

    public function test_no_request_or_a_cookie_that_is_not_a_proof_proves_nothing(): void
    {
        $user = self::user();
        $value = $this->proof->issue($user, 'google')->getValue();

        self::assertFalse($this->proof->isProvenFor($user));
        $tampered = $value;
        $tampered[-1] = 'A' === $tampered[-1] ? 'B' : 'A';
        $this->requests->push(self::request($tampered));
        self::assertFalse($this->proof->isProvenFor($user));
        $this->requests->push(new Request([], [], [], [SsoProof::COOKIE => [$value]]));
        self::assertFalse($this->proof->isProvenFor($user));
        $this->requests->push(self::request((new SignedTokens('kernel-secret', $this->clock))->issue('cwa_trusted_device', (string) $user->getId(), 300, ['s' => $user->getTwoFactorStamp()])));
        self::assertFalse($this->proof->isProvenFor($user));
    }

    public function test_a_sign_in_at_the_provider_is_recent_for_five_minutes_with_a_minute_of_clock_leeway(): void
    {
        $now = $this->clock->now()->getTimestamp();

        self::assertSame(
            [false, true, true, true, true, false],
            array_map($this->proof->isRecent(...), [null, $now - 300, $now, $now + 60, $now - 1, $now + 61]),
        );
        self::assertFalse($this->proof->isRecent($now - 301));
    }

    public function test_the_refusal_asks_for_a_fresh_sign_in_at_the_provider(): void
    {
        $response = SsoProof::refusal();

        self::assertSame([403, 'no-store, private', 'application/problem+json'], [$response->getStatusCode(), $response->headers->get('Cache-Control'), $response->headers->get('Content-Type')]);
        self::assertSame(['title' => 'An error occurred', 'status' => 403, 'detail' => SsoProof::MESSAGE, 'reason' => 'sso_reauthentication_required'], json_decode((string) $response->getContent(), true));
    }

    private static function proof(MockClock $clock, RequestStack $requests, string $prefix): SsoProof
    {
        $routes = (new SsoRouteLoader(true))->load();
        $routes->addPrefix($prefix);

        return new SsoProof(new SignedTokens('kernel-secret', $clock), new UrlGenerator($routes, new RequestContext()), new JWTCookieProvider('api_components', 3600, 'none', '/', 'example.com'), $clock, $requests);
    }

    private static function user(): User
    {
        $user = new User('user', 'user@example.com', true, ['ROLE_USER'], 'hash');
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, Uuid::uuid4());

        return $user;
    }

    private static function request(string $value): Request
    {
        return new Request([], [], [], [SsoProof::COOKIE => $value]);
    }
}
