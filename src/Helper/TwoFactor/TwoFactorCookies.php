<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Helper\TwoFactor;

use Lexik\Bundle\JWTAuthenticationBundle\Security\Http\Cookie\JWTCookieProvider;
use Psr\Clock\ClockInterface;
use Silverback\ApiComponentsBundle\Action\Sso\SsoRouteLoader;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final readonly class TwoFactorCookies
{
    public const string CHALLENGE = 'cwa_two_factor_challenge';
    public const string ENROLMENT = 'cwa_two_factor_enrolment';
    public const string TRUSTED_DEVICE = 'cwa_trusted_device';
    public const int LIFETIME = 300;
    public const string VERIFY_ROUTE = 'api_components_two_factor_verify';
    public const string LOGIN_ROUTE = 'api_components_login_check';
    public const string STAMP = 's';
    public const string SSO_PROVIDER = 'p';

    public function __construct(
        private SignedTokens $tokens,
        private UrlGeneratorInterface $urlGenerator,
        private JWTCookieProvider $jwtCookieProvider,
        private ClockInterface $clock,
    ) {
    }

    public function challenge(AbstractUser $user, ?string $ssoProvider = null): Cookie
    {
        return $this->create(self::CHALLENGE, $this->tokens->issue(self::CHALLENGE, (string) $user->getId(), self::LIFETIME, self::pendingClaims($user, $ssoProvider)), self::LIFETIME, $this->twoFactorPath());
    }

    public function enrolment(AbstractUser $user, ?string $ssoProvider = null): Cookie
    {
        return $this->create(self::ENROLMENT, $this->tokens->issue(self::ENROLMENT, (string) $user->getId(), self::LIFETIME, self::pendingClaims($user, $ssoProvider)), self::LIFETIME, $this->twoFactorPath());
    }

    /**
     * @param array{c: array<string, scalar>} $token
     */
    public static function ssoProvider(array $token): ?string
    {
        $provider = $token['c'][self::SSO_PROVIDER] ?? null;

        return \is_string($provider) ? $provider : null;
    }

    /**
     * @return array<string, scalar>
     */
    private static function pendingClaims(AbstractUser $user, ?string $ssoProvider): array
    {
        return [self::STAMP => $user->getTwoFactorStamp(), ...(null === $ssoProvider ? [] : [self::SSO_PROVIDER => $ssoProvider])];
    }

    /**
     * @return list<Cookie>
     */
    public function trustedDevices(AbstractUser $user, int $lifetime): array
    {
        $value = $this->tokens->issue(self::TRUSTED_DEVICE, (string) $user->getId(), $lifetime, [self::STAMP => $user->getTwoFactorStamp()]);

        return array_map(fn (string $path): Cookie => $this->create(self::TRUSTED_DEVICE, $value, $lifetime, $path), $this->trustedDevicePaths());
    }

    public function clearChallenge(): Cookie
    {
        return $this->create(self::CHALLENGE, '', -1, $this->twoFactorPath());
    }

    public function clearEnrolment(): Cookie
    {
        return $this->create(self::ENROLMENT, '', -1, $this->twoFactorPath());
    }

    /**
     * @return array{sub: string, iat: int, exp: int, n: string, c: array<string, scalar>}|null
     */
    public function readChallenge(Request $request): ?array
    {
        return $this->tokens->read(self::CHALLENGE, $request->cookies->get(self::CHALLENGE));
    }

    /**
     * @return array{sub: string, iat: int, exp: int, n: string, c: array<string, scalar>}|null
     */
    public function readEnrolment(Request $request): ?array
    {
        return $this->tokens->read(self::ENROLMENT, $request->cookies->get(self::ENROLMENT));
    }

    /**
     * @param array{sub: string, iat: int, exp: int, n: string, c: array<string, scalar>} $token
     */
    public static function isCurrentFor(array $token, AbstractUser $user): bool
    {
        return $token['sub'] === (string) $user->getId() && ($token['c'][self::STAMP] ?? null) === $user->getTwoFactorStamp();
    }

    public function isTrustedDevice(Request $request, AbstractUser $user): bool
    {
        $token = $this->tokens->read(self::TRUSTED_DEVICE, $request->cookies->get(self::TRUSTED_DEVICE));

        return null !== $token && self::isCurrentFor($token, $user);
    }

    private function create(string $name, string $value, int $lifetime, string $path): Cookie
    {
        $jwtCookie = $this->jwtCookieProvider->createCookie('header.payload.signature');
        $expires = $lifetime < 0 ? 1 : $this->clock->now()->getTimestamp() + $lifetime;

        return Cookie::create($name, $value, $expires, $path, $jwtCookie->getDomain(), true, true, false, $jwtCookie->getSameSite() ?? Cookie::SAMESITE_LAX);
    }

    private function twoFactorPath(): string
    {
        $path = $this->urlGenerator->generate(self::VERIFY_ROUTE, [], UrlGeneratorInterface::ABSOLUTE_PATH);

        return substr($path, 0, (int) strrpos($path, '/'));
    }

    /**
     * @return list<string>
     */
    private function trustedDevicePaths(): array
    {
        $providers = $this->urlGenerator->generate(SsoRouteLoader::PROVIDERS, [], UrlGeneratorInterface::ABSOLUTE_PATH);

        return [
            $this->urlGenerator->generate(self::LOGIN_ROUTE, [], UrlGeneratorInterface::ABSOLUTE_PATH),
            substr($providers, 0, (int) strrpos($providers, '/') + 1),
        ];
    }
}
