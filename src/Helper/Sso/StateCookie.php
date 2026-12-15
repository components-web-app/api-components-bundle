<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Helper\Sso;

use Lexik\Bundle\JWTAuthenticationBundle\Security\Http\Cookie\JWTCookieProvider;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;

final readonly class StateCookie
{
    public const string NAME = 'cwa_sso_state';

    public function __construct(
        private SsoUrls $urls,
        private JWTCookieProvider $jwtCookieProvider,
        private ClockInterface $clock,
    ) {
    }

    public function create(string $state): Cookie
    {
        return $this->cookie($state, $this->clock->now()->getTimestamp() + AuthorizationRequests::LIFETIME);
    }

    public function clear(): Cookie
    {
        return $this->cookie('', 1);
    }

    public function state(Request $request): ?string
    {
        $cookie = $request->cookies->all()[self::NAME] ?? null;
        $state = $request->query->all()['state'] ?? null;
        if (!\is_string($cookie) || '' === $cookie || !\is_string($state) || !hash_equals($cookie, $state)) {
            return null;
        }

        return $state;
    }

    private function cookie(string $value, int $expires): Cookie
    {
        return Cookie::create(self::NAME, $value, $expires, $this->urls->cookiePath(), $this->jwtCookieProvider->createCookie('header.payload.signature', null, $expires)->getDomain(), true, true, false, Cookie::SAMESITE_LAX);
    }
}
