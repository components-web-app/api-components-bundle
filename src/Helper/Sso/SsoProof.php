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
use Silverback\ApiComponentsBundle\Action\Sso\SsoRouteLoader;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\SignedTokens;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorCookies;
use Silverback\ApiComponentsBundle\Security\Http\ProblemResponses;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final readonly class SsoProof
{
    public const string COOKIE = 'cwa_sso_proof';
    public const int LIFETIME = 300;
    public const int CLOCK_LEEWAY = 60;
    public const string REAUTHENTICATION_REQUIRED = 'sso_reauthentication_required';
    public const string REQUIRED_CODE = '7d2f4c1e-8b6a-4e3d-9f50-1a2b3c4d5e6f';
    public const string MESSAGE = 'Confirm it is you with the provider you sign in with.';
    private const string PROVIDER = 'p';

    public function __construct(
        private SignedTokens $tokens,
        private UrlGeneratorInterface $urlGenerator,
        private JWTCookieProvider $jwtCookieProvider,
        private ClockInterface $clock,
        private RequestStack $requests,
    ) {
    }

    public function issue(AbstractUser $user, string $provider): Cookie
    {
        $value = $this->tokens->issue(self::COOKIE, (string) $user->getId(), self::LIFETIME, [TwoFactorCookies::STAMP => $user->getTwoFactorStamp(), self::PROVIDER => $provider]);

        return $this->cookie($value, $this->clock->now()->getTimestamp() + self::LIFETIME);
    }

    public function clear(): Cookie
    {
        return $this->cookie('', 1);
    }

    private function cookie(string $value, int $expires): Cookie
    {
        $jwtCookie = $this->jwtCookieProvider->createCookie('header.payload.signature');
        $providers = $this->urlGenerator->generate(SsoRouteLoader::PROVIDERS, [], UrlGeneratorInterface::ABSOLUTE_PATH);
        $path = substr($providers, 0, (int) strrpos($providers, '/'));
        $path = substr($path, 0, (int) strrpos($path, '/') + 1);

        return Cookie::create(self::COOKIE, $value, $expires, $path, $jwtCookie->getDomain(), true, true, false, $jwtCookie->getSameSite() ?? Cookie::SAMESITE_LAX);
    }

    public function isProvenFor(AbstractUser $user): bool
    {
        $token = $this->tokens->read(self::COOKIE, $this->requests->getCurrentRequest()?->cookies->all()[self::COOKIE] ?? null);

        return null !== $token && TwoFactorCookies::isCurrentFor($token, $user);
    }

    public function isRecent(?int $authenticatedAt): bool
    {
        $now = $this->clock->now()->getTimestamp();

        return null !== $authenticatedAt && $authenticatedAt >= $now - self::LIFETIME && $authenticatedAt <= $now + self::CLOCK_LEEWAY;
    }

    public static function refusal(): JsonResponse
    {
        return ProblemResponses::forbidden(self::REAUTHENTICATION_REQUIRED, self::MESSAGE);
    }
}
